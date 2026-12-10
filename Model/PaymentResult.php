<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\Api\OrderDataBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderMutexInterface;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

class PaymentResult
{
    public const PENDING_STATUSES = [Order::STATE_PENDING_PAYMENT, 'pending'];

    public function __construct(
        private readonly LockManagerInterface $locks,
        private readonly OrderMutexInterface $mutex,
        private readonly OrderFactory $orderFactory,
        private readonly OrderResource $resource,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderDataBuilder $amounts,
        private readonly Client $client,
        private readonly OrderStatusHistoryRepositoryInterface $history,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Apply a verified webhook. Only webhooks update notification metadata. */
    public function apply(Order $original, array $notification): void
    {
        $data = $notification['data'];
        $notifyId = $notification['notify_id'] ?? '';
        if (!is_string($notifyId)) {
            throw new \DomainException('Invalid notification ID.');
        }

        // Delivery order is not authoritative. Check a potentially destructive failure outside both locks.
        $confirmed = null;
        if (($data['trade_status'] ?? null) === 'FAILED' && $this->mayCancel($original)) {
            $this->validatePayment($original, $data);
            $query = $this->client->queryPayment(
                (string)$original->getIncrementId(),
                $original->getPayment()->getMethod(),
                (int)$original->getStoreId()
            );
            $this->validatePayment($original, $query);
            $confirmed = $query['trade_status'] ?? null;
            if (!in_array($confirmed, ['SUCCESS', 'FAILED'], true)) {
                throw new \DomainException('Conflux has not confirmed a final payment status.');
            }
        }

        $apply = function (Order $order) use ($notification, $data, $notifyId, $confirmed, $original): void {
            $payment = $order->getPayment();
            $flow = $data['flow_order_no'];
            $ids = (array)$payment->getAdditionalInformation('conflux_notify_ids');
            if ($data['trade_status'] === 'SUCCESS' || $confirmed === 'SUCCESS') {
                $terminal = [Order::STATE_CANCELED, Order::STATE_CLOSED, Order::STATE_COMPLETE];
                if (in_array($order->getState(), $terminal, true)) {
                    $this->flagLateSuccess($order, $flow);
                    return;
                }
                $this->recordCapture($order, $flow);
                if ($confirmed === 'SUCCESS') {
                    // The signed notification was FAILED. Do not store it as the source of this capture.
                    $order->addCommentToStatusHistory(__('Conflux confirmed payment despite a failure notification.'));
                    $this->orders->save($order);
                    return;
                }
            } else {
                if ($confirmed !== 'FAILED' || !$this->mayCancel($order) || in_array($notifyId, $ids, true)) {
                    return;
                }
                if ($order->getUpdatedAt() !== $original->getUpdatedAt() || !$order->canCancel()) {
                    throw new \DomainException('Order changed or cannot be canceled.');
                }
                $order->cancel();
                $order->addCommentToStatusHistory(__('Conflux payment failed: %1', $data['fail_reason'] ?? ''));
            }

            if ($notifyId !== '' && !in_array($notifyId, $ids, true)) {
                $ids[] = $notifyId;
                $payment->setAdditionalInformation('conflux_notify_ids', $ids);
            }
            $payment->setAdditionalInformation('conflux_last_notification', $notification);
            $this->orders->save($order);
        };
        $this->withVerifiedPayment($original, $data, $apply, $confirmed === 'FAILED');
    }

    private function mayCancel(Order $order): bool
    {
        $payment = $order->getPayment();
        $last = $payment->getAdditionalInformation('conflux_last_notification');
        $response = $payment->getAdditionalInformation('conflux_response');
        return in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
            && ($last['data']['trade_status'] ?? null) !== 'SUCCESS'
            && ($response['trade_status'] ?? null) !== 'SUCCESS';
    }

    private function flagLateSuccess(Order $order, string $flow): void
    {
        // Persist only a private history entry. Saving a canceled order can recalculate its state.
        $marker = '[Conflux late SUCCESS ' . rawurlencode($flow) . '] ';
        foreach ($order->getStatusHistories() as $entry) {
            if (str_starts_with((string)$entry->getComment(), $marker)) {
                return;
            }
        }
        $comment = $marker . __(
            'Review %1 %2 manually. Check the original Flow, refunds and related orders before fulfillment.',
            $order->getOrderCurrencyCode(),
            $order->getGrandTotal()
        );
        $entry = $order->addCommentToStatusHistory($comment);
        $entry->setIsCustomerNotified(false);
        $this->history->save($entry);
        $this->logger->warning('Conflux late payment requires review for order {order}, Flow {flow}', [
            'order' => $order->getIncrementId(),
            'flow' => $flow,
        ]);
    }

    /** Routine polling can settle a payment but must never cancel an order early. */
    public function reconcilePending(int $orderId): void
    {
        $original = $this->orderFactory->create();
        $this->resource->load($original, $orderId);
        if (!$this->isPendingCandidate($original)) {
            return;
        }
        $payment = $original->getPayment();
        $response = $payment->getAdditionalInformation('conflux_response');
        $flow = $response['flow_order_no'] ?? $payment->getLastTransId();
        if (!is_string($flow) || $flow === '' || $this->alreadyCaptured($original, $flow)) {
            return;
        }

        // Keep network waits outside the Flow and order locks.
        $data = $this->client->queryPayment(
            (string)$original->getIncrementId(),
            $payment->getMethod(),
            (int)$original->getStoreId()
        );
        $status = $data['trade_status'] ?? null;
        if (in_array($status, ['PENDING', 'FAILED'], true)) {
            return;
        }
        if ($status !== 'SUCCESS' || ($data['flow_order_no'] ?? null) !== $flow) {
            throw new \DomainException('Unexpected reconciliation status or Flow.');
        }
        $this->withVerifiedPayment($original, $data, function (Order $order) use ($original, $data): void {
            if (!$this->isPendingCandidate($order) || $order->getUpdatedAt() !== $original->getUpdatedAt()) {
                return;
            }
            $this->recordCapture($order, $data['flow_order_no']);
            $order->addCommentToStatusHistory(__('Conflux payment verified by scheduled reconciliation.'));
            $this->orders->save($order);
        });
    }

    private function isPendingCandidate(Order $order): bool
    {
        return $order->getId()
            && in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
            && in_array($order->getStatus(), self::PENDING_STATUSES, true)
            && in_array($order->getPayment()?->getMethod(), [Checkout::METHOD_CODE, Direct::METHOD_CODE], true)
            && !$order->getRelationParentId() && !$order->getRelationParentRealId()
            && !$order->getRelationChildId() && !$order->getRelationChildRealId()
            && (float)$order->getTotalInvoiced() === 0.0 && (float)$order->getTotalRefunded() === 0.0
            && (float)$order->getTotalCanceled() === 0.0;
    }

    /** Return true only when Magento has actually canceled the expired order. */
    public function applyExpiry(Order $original, array $data, callable $cancel): bool
    {
        $apply = function (Order $order) use ($original, $data, $cancel): bool {
            if (
                $order->getStatus() !== Order::STATE_PENDING_PAYMENT
                || !in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
                || $order->getUpdatedAt() !== $original->getUpdatedAt()
            ) {
                return false;
            }

            if ($data['trade_status'] === 'SUCCESS') {
                $this->recordCapture($order, $data['flow_order_no']);
                $order->addCommentToStatusHistory(__('Conflux payment verified by the order expiry check.'));
                $this->orders->save($order);
                return false;
            }

            if (!$this->mayCancel($order) || !$order->canCancel()) {
                throw new \DomainException('Payment history or order state conflicts with cancellation.');
            }
            return $cancel((int)$order->getId());
        };

        return (bool)$this->withVerifiedPayment($original, $data, $apply, ($data['trade_status'] ?? null) === 'FAILED');
    }

    private function withVerifiedPayment(
        Order $original,
        array $data,
        callable $apply,
        bool $cancelPending = false
    ): mixed {
        $flow = $data['flow_order_no'] ?? null;
        if (!is_string($flow) || !preg_match('/^[!-~]{1,100}$/D', $flow)) {
            throw new \DomainException('Invalid Flow number.');
        }
        if (!in_array($data['trade_status'] ?? null, ['SUCCESS', 'FAILED'], true)) {
            throw new \DomainException('Unexpected payment status.');
        }
        $key = self::flowLockKey($flow);
        $locked = false;
        // A cancellation must leave the Flow available while waiting for the order.
        if (!$cancelPending) {
            $locked = $this->locks->lock($key, 5);
            if (!$locked) {
                throw new \RuntimeException('Conflux Flow is busy.');
            }
        }
        try {
            $orderId = (int)$original->getEntityId();
            $process = function () use ($original, $orderId, $data, $flow, $apply, $key, &$locked) {
                if (!$locked) {
                    // Never wait in reverse lock order. A webhook may own the Flow and need this row.
                    $locked = $this->locks->lock($key, 0);
                    if (!$locked) {
                        throw new \DomainException('Cancellation deferred while the Conflux Flow is busy.');
                    }
                }
                $order = $this->orderFactory->create();
                $this->resource->load($order, $orderId);
                if (
                    !$order->getId() || (int)$order->getStoreId() !== (int)$original->getStoreId()
                    || $order->getPayment()->getMethod() !== $original->getPayment()->getMethod()
                    || $order->getIncrementId() !== ($data['mch_order_no'] ?? null)
                ) {
                    throw new \DomainException('Order changed during verification.');
                }

                $this->validatePayment($order, $data);
                if ($this->alreadyCaptured($order, $flow)) {
                    return false;
                }
                // A late delivery for a reconciled original must not reopen it or book the Flow again.
                if ($order->isCanceled() && $this->assignedToRebuild($order, $flow)) {
                    return false;
                }
                $this->checkFlowOwnership($order, $flow);
                return $apply($order);
            };
            return $this->mutex->execute($orderId, $process);
        } finally {
            // Hold the Flow through commit or rollback, including a successful cancellation.
            if ($locked) {
                $this->locks->unlock($key);
            }
        }
    }

    public static function flowLockKey(string $flow): string
    {
        return 'conflux_flow_' . substr(hash('sha256', strtolower($flow)), 0, 32);
    }

    private function assignedToRebuild(Order $order, string $flow): bool
    {
        $payment = $order->getPayment();
        $childId = (int)$payment->getAdditionalInformation('conflux_rebuilt_order_id');
        if (!$childId || $childId !== (int)$order->getRelationChildId()
            || $payment->getAdditionalInformation('conflux_rebuilt_flow') !== $flow
        ) {
            return false;
        }
        $child = $this->orderFactory->create();
        $this->resource->load($child, $childId);
        return (int)$child->getRelationParentId() === (int)$order->getId()
            && $child->getPayment()->getAdditionalInformation('conflux_rebuilt_flow') === $flow
            && $this->alreadyCaptured($child, $flow);
    }

    public function validateRebuiltSource(Order $order, array $data): void
    {
        $this->validatePayment($order, $data, true);
        if ($this->alreadyCaptured($order, $data['flow_order_no'])) {
            throw new \DomainException('The original order has already been paid.');
        }
        $this->checkFlowOwnership($order, $data['flow_order_no'], true);
    }

    private function validatePayment(Order $order, array $data, bool $manual = false): void
    {
        $payment = $order->getPayment();
        $response = (array)$payment->getAdditionalInformation('conflux_response');
        $flow = $data['flow_order_no'] ?? null;
        $lastId = (string)$payment->getLastTransId();
        $initialized = $response['flow_order_no'] ?? $lastId;
        // A manual recovery may be the first time a missing Flow is stored locally.
        if ($initialized === '' && $order->isCanceled() && $payment->getAdditionalInformation('conflux_rebuilt_order_id')) {
            $initialized = $payment->getAdditionalInformation('conflux_rebuilt_flow');
        }
        if (
            !is_string($flow) || $flow === '' || ($initialized !== $flow && (!$manual || $initialized !== ''))
            || ($lastId !== '' && $lastId !== $flow)
        ) {
            throw new \DomainException('Flow does not match the initialized payment.');
        }
        $currency = (string)$order->getOrderCurrencyCode();
        try {
            $amount = $this->amounts->orderAmount($order);
        } catch (LocalizedException $e) {
            throw new \DomainException('Invalid order amount or currency.', 0, $e);
        }
        $validAmounts = [$amount, (string)$amount];
        if (
            ($data['currency'] ?? null) !== $currency || !in_array($data['amount'] ?? null, $validAmounts, true)
            || (isset($response['currency']) && $response['currency'] !== $currency)
            || (isset($response['amount']) && !in_array($response['amount'], $validAmounts, true))
        ) {
            throw new \DomainException('Order, checkout and notification amounts or currencies disagree.');
        }
        foreach ([$data, $response] as $source) {
            $params = $source['custom_params'] ?? [];
            if (
                ($source['mch_order_no'] ?? $order->getIncrementId()) !== $order->getIncrementId()
                || !is_array($params)
                || (isset($params['magento_order_id'])
                    && !in_array($params['magento_order_id'], [(int)$order->getId(), (string)$order->getId()], true))
            ) {
                throw new \DomainException('Payment references a different order.');
            }
        }
    }

    private function checkFlowOwnership(Order $order, string $flow, bool $allMethods = false): void
    {
        $db = $this->resource->getConnection();
        foreach (['sales_payment_transaction' => 'txn_id', 'sales_invoice' => 'transaction_id'] as $table => $field) {
            $select = $db->select()
                ->from(['s' => $this->resource->getTable($table)], 'order_id')
                ->join(['p' => $this->resource->getTable('sales_order_payment')], 'p.parent_id = s.order_id', [])
                ->where('s.order_id <> ?', $order->getId())
                ->where('s.' . $field . ' = ?', $flow)
                ->limit(1);
            if (!$allMethods) {
                $select->where('p.method IN (?)', [Checkout::METHOD_CODE, Direct::METHOD_CODE]);
            }
            if ($table === 'sales_payment_transaction') {
                $select->where('s.txn_type = ?', Transaction::TYPE_CAPTURE);
            }
            if ($db->fetchOne($select)) {
                throw new \DomainException('Flow already booked on a different order.');
            }
        }
    }

    private function alreadyCaptured(Order $order, string $flow): bool
    {
        $db = $this->resource->getConnection();
        $captures = $db->fetchAll($db->select()
            ->from($this->resource->getTable('sales_payment_transaction'), ['payment_id', 'txn_id'])
            ->where('order_id = ?', $order->getId())
            ->where('txn_type = ?', Transaction::TYPE_CAPTURE)
            ->limit(2));
        $payment = $order->getPayment();
        $invoices = $order->getInvoiceCollection();
        if (
            !$captures && !$invoices->count()
            && (float)$order->getTotalPaid() === 0.0 && (float)$order->getBaseTotalPaid() === 0.0
            && (float)$payment->getAmountPaid() === 0.0 && (float)$payment->getBaseAmountPaid() === 0.0
            && (float)$payment->getBaseAmountPaidOnline() === 0.0
        ) {
            return false;
        }
        $invoice = $invoices->getFirstItem();
        if (
            count($captures) !== 1 || $captures[0]['txn_id'] !== $flow
            || (int)$captures[0]['payment_id'] !== (int)$payment->getId()
            || $invoices->count() !== 1 || !$this->isSettled($order, $invoice, $flow)
        ) {
            throw new \DomainException('Existing sales activity requires manual reconciliation.');
        }
        return true;
    }

    public function recordCapture(Order $order, string $flow): void
    {
        if (!$order->canInvoice() || (float)$order->getTotalCanceled() > 0) {
            throw new \DomainException('Order cannot be invoiced.');
        }

        // Conflux has already charged the customer. Magento expects the base amount here.
        $payment = $order->getPayment();
        $payment->setTransactionId($flow);
        $payment->setIsTransactionPending(false);
        $payment->setCurrencyCode($order->getBaseCurrencyCode());
        $payment->registerCaptureNotification((float)$order->getBaseGrandTotal());
        $invoice = $payment->getCreatedInvoice();
        $transaction = $payment->getCreatedTransaction();
        if (
            !$invoice || !$this->isSettled($order, $invoice, $flow)
            || !$transaction || $transaction->getTxnType() !== Transaction::TYPE_CAPTURE
            || $transaction->getTxnId() !== $flow
        ) {
            throw new \RuntimeException('Conflux capture did not fully settle the order.');
        }
        $payment->setAdditionalInformation('conflux_captured_flow', $flow);
        $order->addCommentToStatusHistory(__('Conflux payment succeeded. Flow order: %1', $flow));
    }

    private function isSettled(Order $order, Invoice $invoice, string $flow): bool
    {
        return (int)$invoice->getState() === Invoice::STATE_PAID && $invoice->getTransactionId() === $flow
            && round((float)$invoice->getGrandTotal(), 4) === (float)$order->getGrandTotal()
            && round((float)$invoice->getBaseGrandTotal(), 4) === (float)$order->getBaseGrandTotal()
            && round((float)$order->getTotalPaid(), 4) === (float)$order->getGrandTotal()
            && round((float)$order->getBaseTotalPaid(), 4) === (float)$order->getBaseGrandTotal()
            && round((float)$order->getPayment()->getAmountPaid(), 4) === (float)$order->getGrandTotal()
            && round((float)$order->getPayment()->getBaseAmountPaid(), 4) === (float)$order->getBaseGrandTotal();
    }
}
