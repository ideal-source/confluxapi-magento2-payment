<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Model\Api\OrderDataBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderMutexInterface;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;

class PaymentResult
{
    public function __construct(
        private readonly LockManagerInterface $locks,
        private readonly OrderMutexInterface $mutex,
        private readonly OrderFactory $orderFactory,
        private readonly OrderResource $resource,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderDataBuilder $amounts
    ) {
    }

    /** Apply a verified webhook. Only webhooks update notification metadata. */
    public function apply(Order $original, array $notification): void
    {
        $data = $notification['data'];
        $this->withVerifiedPayment($original, $data, function (Order $order) use ($notification, $data): void {
            $payment = $order->getPayment();
            $flow = $data['flow_order_no'];
            $notifyId = $notification['notify_id'] ?? '';
            if (!is_string($notifyId)) {
                throw new \DomainException('Invalid notification ID.');
            }
            $ids = (array)$payment->getAdditionalInformation('conflux_notify_ids');
            $status = $data['trade_status'] ?? '';
            if ($status === 'SUCCESS') {
                $this->recordCapture($order, $flow);
            } else {
                if ($order->isCanceled() || in_array($notifyId, $ids, true)) {
                    return;
                }
                if (!$order->canCancel()) {
                    throw new \DomainException('Order cannot be canceled.');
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
        });
    }

    /** Return true only when Magento has actually canceled the expired order. */
    public function applyExpiry(Order $original, array $data, callable $cancel): bool
    {
        return (bool)$this->withVerifiedPayment($original, $data, function (Order $order) use ($original, $data, $cancel): bool {
            if ($order->getStatus() !== Order::STATE_PENDING_PAYMENT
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

            $payment = $order->getPayment();
            $last = $payment->getAdditionalInformation('conflux_last_notification');
            $response = $payment->getAdditionalInformation('conflux_response');
            if (($last['data']['trade_status'] ?? null) === 'SUCCESS'
                || ($response['trade_status'] ?? null) === 'SUCCESS'
                || !$order->canCancel()
            ) {
                throw new \DomainException('Payment history or order state conflicts with cancellation.');
            }
            return $cancel((int)$order->getId());
        });
    }

    private function withVerifiedPayment(Order $original, array $data, callable $apply): mixed
    {
        $flow = $data['flow_order_no'] ?? null;
        if (!is_string($flow) || !preg_match('/^[!-~]{1,100}$/D', $flow)) {
            throw new \DomainException('Invalid Flow number.');
        }
        if (!in_array($data['trade_status'] ?? null, ['SUCCESS', 'FAILED'], true)) {
            throw new \DomainException('Unexpected payment status.');
        }
        // Acquire the Flow lock before the sales transaction so the next reader sees its commit.
        $key = 'conflux_flow_' . substr(hash('sha256', strtolower($flow)), 0, 32);
        if (!$this->locks->lock($key, 5)) {
            throw new \RuntimeException('Conflux Flow is busy.');
        }
        try {
            $orderId = (int)$original->getEntityId();
            return $this->mutex->execute($orderId, function () use ($original, $orderId, $data, $flow, $apply) {
                $order = $this->orderFactory->create();
                $this->resource->load($order, $orderId);
                if (!$order->getId() || (int)$order->getStoreId() !== (int)$original->getStoreId()
                    || $order->getPayment()->getMethod() !== $original->getPayment()->getMethod()
                    || $order->getIncrementId() !== ($data['mch_order_no'] ?? null)
                ) {
                    throw new \DomainException('Order changed during verification.');
                }

                $this->validatePayment($order, $data);
                if ($this->alreadyCaptured($order, $flow)) {
                    return false;
                }
                $this->checkFlowOwnership($order, $flow);
                return $apply($order);
            });
        } finally {
            $this->locks->unlock($key);
        }
    }

    private function validatePayment(Order $order, array $data): void
    {
        $payment = $order->getPayment();
        $response = (array)$payment->getAdditionalInformation('conflux_response');
        $flow = $data['flow_order_no'];
        $lastId = (string)$payment->getLastTransId();
        if (($response['flow_order_no'] ?? $lastId) !== $flow || ($lastId !== '' && $lastId !== $flow)) {
            throw new \DomainException('Flow does not match the initialized payment.');
        }
        $currency = (string)$order->getOrderCurrencyCode();
        try {
            $amount = $this->amounts->orderAmount($order);
        } catch (LocalizedException $e) {
            throw new \DomainException('Invalid order amount or currency.', 0, $e);
        }
        $validAmounts = [$amount, (string)$amount];
        if (($data['currency'] ?? null) !== $currency || !in_array($data['amount'] ?? null, $validAmounts, true)
            || (isset($response['currency']) && $response['currency'] !== $currency)
            || (isset($response['amount']) && !in_array($response['amount'], $validAmounts, true))
        ) {
            throw new \DomainException('Order, checkout and notification amounts or currencies disagree.');
        }
        foreach ([$data, $response] as $source) {
            $params = $source['custom_params'] ?? [];
            if (($source['mch_order_no'] ?? $order->getIncrementId()) !== $order->getIncrementId()
                || !is_array($params)
                || (isset($params['magento_order_id'])
                    && !in_array($params['magento_order_id'], [(int)$order->getId(), (string)$order->getId()], true))
            ) {
                throw new \DomainException('Payment references a different order.');
            }
        }
    }

    private function checkFlowOwnership(Order $order, string $flow): void
    {
        $db = $this->resource->getConnection();
        foreach (['sales_payment_transaction' => 'txn_id', 'sales_invoice' => 'transaction_id'] as $table => $field) {
            $select = $db->select()
                ->from(['s' => $this->resource->getTable($table)], 'order_id')
                ->join(['p' => $this->resource->getTable('sales_order_payment')], 'p.parent_id = s.order_id', [])
                ->where('p.method IN (?)', [Checkout::METHOD_CODE, Direct::METHOD_CODE])
                ->where('s.order_id <> ?', $order->getId())
                ->where('s.' . $field . ' = ?', $flow)
                ->limit(1);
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
        if (!$captures && !$invoices->count()
            && (float)$order->getTotalPaid() === 0.0 && (float)$order->getBaseTotalPaid() === 0.0
            && (float)$payment->getAmountPaid() === 0.0 && (float)$payment->getBaseAmountPaid() === 0.0
            && (float)$payment->getBaseAmountPaidOnline() === 0.0
        ) {
            return false;
        }
        $invoice = $invoices->getFirstItem();
        if (count($captures) !== 1 || $captures[0]['txn_id'] !== $flow
            || (int)$captures[0]['payment_id'] !== (int)$payment->getId()
            || $invoices->count() !== 1 || !$this->isSettled($order, $invoice, $flow)
        ) {
            throw new \DomainException('Existing sales activity requires manual reconciliation.');
        }
        return true;
    }

    private function recordCapture(Order $order, string $flow): void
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
        if (!$invoice || !$this->isSettled($order, $invoice, $flow)
            || !$transaction || $transaction->getTxnType() !== Transaction::TYPE_CAPTURE
            || $transaction->getTxnId() !== $flow
        ) {
            throw new \RuntimeException('Conflux capture did not fully settle the order.');
        }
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
