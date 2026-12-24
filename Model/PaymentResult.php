<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\Api\OrderDataBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderMutexInterface;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Payment as PaymentResource;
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
        private readonly PaymentResource $payments,
        private readonly PaymentHistory $transactions,
        private readonly OrderStatusHistoryRepositoryInterface $history,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Commit the attempt before sending money requests. An ambiguous HTTP failure must not release it. */
    public function beginInitialization(OrderInterface $original, mixed $attempt = null, string $lastFour = ''): void
    {
        $id = (int)$original->getEntityId();
        $claimed = $this->mutex->execute($id, function () use ($id, $original, $attempt, $lastFour): bool {
            $order = $this->orderFactory->create();
            $this->resource->load($order, $id);
            $payment = $order->getPayment();
            if (!$payment || $order->getIncrementId() !== $original->getIncrementId()
                || (int)$order->getStoreId() !== (int)$original->getStoreId()
                || $payment->getMethod() !== $original->getPayment()->getMethod()
                || $order->getGrandTotal() !== $original->getGrandTotal()
                || $order->getOrderCurrencyCode() !== $original->getOrderCurrencyCode()
            ) {
                throw new \DomainException('Checkout order changed.');
            }
            if ($payment->getMethod() === Direct::METHOD_CODE
                && (!is_string($attempt) || !preg_match('/^[a-f0-9]{32}$/D', $attempt)
                    || $payment->getAdditionalInformation('conflux_attempt_hash') !== hash('sha256', $attempt)
                    || $payment->getAdditionalInformation('conflux_card_number_masked') !== '****' . $lastFour)
            ) {
                throw new \DomainException('Checkout attempt does not match this order.');
            }
            if (!$this->isPendingCandidate($order) || $payment->getAdditionalInformation('conflux_started')
                || $this->initializedFlow($order) !== '' || $payment->getAdditionalInformation('conflux_response') !== null
                || $this->alreadyCaptured($order, '')
            ) {
                return false;
            }
            $payment->setAdditionalInformation('conflux_started', true);
            $this->payments->save($payment);
            return true;
        });
        if (!$claimed) {
            // Re-read payment status outside the order lock. The redirect handler recognizes settled orders.
            $this->reconcilePending($id);
            throw new LocalizedException(__('Payment status changed. Please check your order before retrying.'));
        }
    }

    /** Keep only the gateway fields needed for reconciliation, even if the provider echoes its request. */
    private function paymentMetadata(array $data): array
    {
        $metadata = array_intersect_key($data, array_flip([
            'mch_order_no', 'flow_order_no', 'amount', 'currency', 'trade_status',
        ]));
        if (isset($data['custom_params']['magento_order_id'])) {
            $metadata['custom_params'] = ['magento_order_id' => $data['custom_params']['magento_order_id']];
        }
        return $metadata;
    }

    /**
     * Return true if a webhook already settled the order while checkout was waiting.
     * With no response, only check the result. Never save the checkout session's stale order.
     */
    public function finishInitialization(OrderInterface $original, ?array $data): bool
    {
        $id = (int)$original->getEntityId();
        return $this->mutex->execute($id, function () use ($id, $original, $data): bool {
            $order = $this->orderFactory->create();
            $this->resource->load($order, $id);
            $payment = $order->getPayment();
            if (!$order->getId() || !$payment || $order->getIncrementId() !== $original->getIncrementId()
                || (int)$order->getStoreId() !== (int)$original->getStoreId()
                || $payment->getMethod() !== $original->getPayment()->getMethod()
            ) {
                throw new \DomainException('Order changed during initialization.');
            }
            $flow = $data['flow_order_no'] ?? '';
            $known = $this->initializedFlow($order);
            if (!is_string($flow) || ($known !== '' && $flow !== '' && $known !== $flow)
                || (isset($data['mch_order_no']) && $data['mch_order_no'] !== $order->getIncrementId())
            ) {
                throw new \DomainException('Conflicting Conflux initialization.');
            }
            if ($known !== '' && $payment->getAdditionalInformation('conflux_captured_flow') === $known
                && $this->alreadyCaptured($order, $known)
            ) {
                return true;
            }
            if ($data === null) {
                return false;
            }
            if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
                || (float)$order->getTotalPaid() !== 0.0 || $order->hasInvoices()
                || ($known !== '' && $flow === '')
            ) {
                throw new \DomainException('Order is no longer awaiting initialization.');
            }
            $payment->setAdditionalInformation('conflux_response', $this->paymentMetadata($data));
            if ($flow !== '') {
                $payment->setTransactionId($flow);
                $payment->setLastTransId($flow);
            }
            $this->clearCardData($order);
            $order->addCommentToStatusHistory(__('Conflux payment was initialized. Flow order: %1', $flow));
            $this->orders->save($order);
            return false;
        });
    }

    private function initializedFlow(Order $order): string
    {
        $payment = $order->getPayment();
        $response = $payment->getAdditionalInformation('conflux_response');
        $flow = $response['flow_order_no'] ?? '';
        $last = (string)$payment->getLastTransId();
        if (!is_string($flow) || ($flow !== '' && $last !== '' && $flow !== $last)) {
            throw new \DomainException('Conflicting local Conflux Flow.');
        }
        return $flow !== '' ? $flow : $last;
    }

    private function queryPayment(Order $order): array
    {
        return $this->client->queryPayment(
            (string)$order->getIncrementId(),
            $order->getPayment()->getMethod(),
            (int)$order->getStoreId()
        );
    }

    /** Apply a verified webhook. Only webhooks update notification metadata. */
    public function apply(Order $original, array $notification): void
    {
        $data = $notification['data'];
        $notifyId = $notification['notify_id'] ?? '';
        if (!is_string($notifyId)) {
            throw new \DomainException('Invalid notification ID.');
        }

        // A signed notification alone must never establish a missing Flow.
        $earlySuccess = ($data['trade_status'] ?? null) === 'SUCCESS'
            && $this->isPendingCandidate($original) && $this->initializedFlow($original) === '';
        $confirmed = null;
        if ($earlySuccess) {
            $this->validatePayment($original, $data, true);
            $query = $this->queryPayment($original);
            if (($query['trade_status'] ?? null) !== 'SUCCESS'
                || ($query['flow_order_no'] ?? null) !== $data['flow_order_no']
            ) {
                throw new \DomainException('Conflux has not confirmed the notified payment.');
            }
            $this->validatePayment($original, $query, true);
        } elseif (($data['trade_status'] ?? null) === 'FAILED' && $this->mayCancel($original)) {
            $this->validatePayment($original, $data);
            $query = $this->queryPayment($original);
            $this->validatePayment($original, $query);
            $confirmed = $query['trade_status'] ?? null;
            if (!in_array($confirmed, ['SUCCESS', 'FAILED'], true)) {
                throw new \DomainException('Conflux has not confirmed a final payment status.');
            }
        }

        $apply = function (Order $order) use ($data, $notifyId, $confirmed, $original): void {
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
                $order->addCommentToStatusHistory(__('Conflux payment failed.'));
            }

            if ($notifyId !== '' && !in_array($notifyId, $ids, true)) {
                $ids[] = $notifyId;
                $payment->setAdditionalInformation('conflux_notify_ids', $ids);
            }
            $payment->setAdditionalInformation('conflux_last_notification', [
                'notify_id' => $notifyId,
                'data' => $this->paymentMetadata($data),
            ]);
            $this->orders->save($order);
        };
        $this->withVerifiedPayment(
            $original, $confirmed === 'SUCCESS' ? $query : $data, $apply,
            cancelPending: $confirmed === 'FAILED',
            allowRecovery: $earlySuccess
        );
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

    /** Only an actual local capture, with a matching invoice, permits the success page. */
    public function checkoutStatus(int $orderId, bool $refresh = true): string
    {
        try {
            $outcome = $refresh ? $this->poll($orderId) : null;
        } catch (\Throwable $e) {
            $this->logger->warning('Conflux status check deferred for order ID {id} ({type})', [
                'id' => $orderId, 'type' => get_class($e),
            ]);
            $outcome = null;
        }

        // A notification may have committed while the gateway query was in flight.
        $order = $this->orderFactory->create();
        $this->resource->load($order, $orderId);
        if (!$order->getId() || !$order->getPayment()) {
            return 'PENDING';
        }
        if ($order->isCanceled()) {
            return 'FAILED';
        }
        if ($order->getState() === Order::STATE_CLOSED || (float)$order->getTotalRefunded() > 0) {
            return 'REFUNDED';
        }
        try {
            $flow = $this->initializedFlow($order);
            if ($flow !== '' && $this->alreadyCaptured($order, $flow)) {
                return 'SUCCESS';
            }
            if ($outcome === 'FAILED' && $this->isPendingCandidate($order) && $this->mayCancel($order)) {
                return 'FAILED';
            }
        } catch (\DomainException $e) {
            return 'PENDING';
        }
        return 'PENDING';
    }

    /** Routine polling can settle a payment but must never cancel an order early. */
    public function reconcilePending(int $orderId): void
    {
        $this->poll($orderId);
    }

    private function poll(int $orderId): ?string
    {
        $original = $this->orderFactory->create();
        $this->resource->load($original, $orderId);
        if (!$this->isPendingCandidate($original)) {
            return null;
        }
        $flow = $this->initializedFlow($original);
        if ($this->alreadyCaptured($original, $flow)) {
            return null;
        }

        // Keep network waits outside the Flow and order locks.
        $data = $this->queryPayment($original);
        $status = $data['trade_status'] ?? null;
        if ($status === 'PENDING') {
            return null;
        }
        if ($status === 'FAILED') {
            $this->validatePayment($original, $data);
            return 'FAILED';
        }
        if ($status !== 'SUCCESS' || ($flow !== '' && ($data['flow_order_no'] ?? null) !== $flow)) {
            throw new \DomainException('Unexpected reconciliation status or Flow.');
        }
        $this->withVerifiedPayment($original, $data, function (Order $order) use ($original, $data): void {
            if (!$this->isPendingCandidate($order) || $order->getUpdatedAt() !== $original->getUpdatedAt()) {
                return;
            }
            $this->recordCapture($order, $data['flow_order_no']);
            $order->addCommentToStatusHistory(__('Conflux payment verified by scheduled reconciliation.'));
            $this->orders->save($order);
        }, allowRecovery: $flow === '');
        return 'SUCCESS';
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

        return (bool)$this->withVerifiedPayment(
            $original, $data, $apply,
            cancelPending: ($data['trade_status'] ?? null) === 'FAILED',
            allowRecovery: ($data['trade_status'] ?? null) === 'SUCCESS' && $this->initializedFlow($original) === ''
        );
    }

    private function withVerifiedPayment(
        Order $original,
        array $data,
        callable $apply,
        bool $cancelPending = false,
        bool $allowRecovery = false
    ): mixed {
        $flow = $data['flow_order_no'] ?? null;
        if (!is_string($flow) || !preg_match('/^[!-~]{1,100}$/D', $flow)) {
            throw new \DomainException('Invalid Flow number.');
        }
        if (!in_array($data['trade_status'] ?? null, ['SUCCESS', 'FAILED'], true)) {
            throw new \DomainException('Unexpected payment status.');
        }
        // Never hold sales or Flow locks across paginated history requests.
        $checkHistory = $data['trade_status'] === 'SUCCESS'
            && !in_array($original->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED, Order::STATE_COMPLETE], true)
            && !$this->alreadyCaptured($original, $flow);
        if ($checkHistory) {
            $this->validatePayment($original, $data, $allowRecovery);
            $this->transactions->check(
                $data,
                $original->getPayment()->getMethod(),
                (int)$original->getStoreId(),
                (string)$original->getCreatedAt()
            );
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
            $process = function () use ($original, $orderId, $data, $flow, $apply, $key, &$locked, $allowRecovery, $checkHistory) {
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

                $recover = $allowRecovery && $data['trade_status'] === 'SUCCESS' && $this->initializedFlow($order) === '';
                $this->validatePayment($order, $data, $recover);
                if ($this->alreadyCaptured($order, $flow)) {
                    return false;
                }
                if ($data['trade_status'] === 'SUCCESS' && !$checkHistory
                    && !in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED, Order::STATE_COMPLETE], true)
                ) {
                    throw new \DomainException('Payment history must be checked before capture.');
                }
                // A late delivery for a reconciled original must not reopen it or book the Flow again.
                if ($order->isCanceled() && $this->assignedToRebuild($order, $flow)) {
                    return false;
                }
                if ($recover) {
                    $this->checkRecovery($order, $original, $flow);
                }
                $this->checkFlowOwnership($order, $flow, $recover);
                if ($recover) {
                    $order->addCommentToStatusHistory(__('Conflux Flow %1 verified by merchant order number.', $flow))
                        ->setIsCustomerNotified(false);
                }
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

    /** Called only under the Flow and order locks, after a successful merchant-order lookup. */
    private function checkRecovery(Order $order, Order $original, string $flow): void
    {
        $payment = $order->getPayment();
        $last = $payment->getAdditionalInformation('conflux_last_notification');
        if (!$this->isPendingCandidate($order) || $order->getUpdatedAt() !== $original->getUpdatedAt()
            || $order->getPaymentsCollection()->count() !== 1 || $order->hasShipments() || $order->hasCreditmemos()
            || $payment->getAdditionalInformation('conflux_captured_flow')
            || $payment->getAdditionalInformation('conflux_rebuilt_flow')
            || ($last['data']['flow_order_no'] ?? $flow) !== $flow
        ) {
            throw new \DomainException('Order cannot be matched automatically to a new Flow.');
        }
        // Increment IDs need only be unique within a Magento store.
        $db = $this->resource->getConnection();
        $duplicate = $db->select()->from($this->resource->getMainTable(), 'entity_id')
            ->where('increment_id = ?', $order->getIncrementId())->where('entity_id <> ?', $order->getId())->limit(1);
        $activity = $db->select()->from($this->resource->getTable('sales_payment_transaction'), 'transaction_id')
            ->where('order_id = ?', $order->getId())->limit(1);
        if ($db->fetchOne($duplicate) || $db->fetchOne($activity)) {
            throw new \DomainException('Ambiguous order number or existing payment transaction.');
        }
    }

    private function validatePayment(Order $order, array $data, bool $allowMissingFlow = false): void
    {
        $payment = $order->getPayment();
        $response = (array)$payment->getAdditionalInformation('conflux_response');
        $flow = $data['flow_order_no'] ?? null;
        $initialized = $this->initializedFlow($order);
        if ($initialized === '' && $order->isCanceled() && $payment->getAdditionalInformation('conflux_rebuilt_order_id')) {
            $initialized = $payment->getAdditionalInformation('conflux_rebuilt_flow');
        }
        if (
            !is_string($flow) || $flow === '' || ($initialized !== $flow && (!$allowMissingFlow || $initialized !== ''))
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

    public function assertRefundableCapture(Order $order, string $flow): void
    {
        if ($order->getPayment()->getAdditionalInformation('conflux_captured_flow') !== $flow
            || $order->getPayment()->getAdditionalInformation('conflux_rebuilt_flow')
            || !$this->alreadyCaptured($order, $flow)
        ) {
            throw new \DomainException('Refund does not match a settled Conflux capture.');
        }
        $this->checkFlowOwnership($order, $flow);
    }

    public function recordCapture(Order $order, string $flow): void
    {
        if (!$order->canInvoice() || (float)$order->getTotalCanceled() > 0) {
            throw new \DomainException('Order cannot be invoiced.');
        }

        // Conflux has already charged the customer. Magento expects the base amount here.
        $payment = $order->getPayment();
        $this->clearCardData($order);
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

    private function clearCardData(Order $order): void
    {
        $payment = $order->getPayment();
        if ($payment->getMethod() !== Direct::METHOD_CODE) {
            return;
        }
        $number = (string)$payment->getAdditionalInformation('conflux_card_number');
        if ($number !== '' && !$payment->getAdditionalInformation('conflux_card_number_masked')) {
            $payment->setAdditionalInformation('conflux_card_number_masked', Direct::maskCardNumber($number));
        }
        $payment->unsAdditionalInformation('conflux_card_number');
        $payment->unsAdditionalInformation('conflux_cvv');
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
