<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\Api\OrderDataBuilder;
use Magento\Sales\Api\CreditmemoManagementInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderMutexInterface;

/** Conflux has already returned the money. Only create an offline Magento credit memo. */
class RefundResult
{
    private const PREFIX = 'conflux-refund-';

    public function __construct(
        private readonly Client $client,
        private readonly OrderDataBuilder $amounts,
        private readonly PaymentResult $payments,
        private readonly OrderFactory $orders,
        private readonly OrderMutexInterface $mutex,
        private readonly CreditmemoFactory $memos,
        private readonly CreditmemoManagementInterface $management
    ) {
    }

    /** Called only after verifying the exact signed data_raw. */
    public function notify(Order $order, array $data): void
    {
        if (isset($data['trade_status'])
            || !in_array($data['refund_status'] ?? null, ['SUCCESS', 'FAILED', 'PENDING', 'PROCESSING'], true)
        ) {
            throw new \DomainException('Invalid refund notification.');
        }
        if ($data['refund_status'] !== 'SUCCESS') {
            return;
        }
        if (($data['pay_amount'] ?? null) !== $this->amounts->orderAmount($order)) {
            throw new \DomainException('Original payment amount mismatch.');
        }
        $data['refund_currency'] = $data['currency'] ?? null;
        $this->apply($order, $data);
    }

    /** The signed event or transaction list binds the refund to the original payment. */
    public function apply(Order $order, array $data): void
    {
        $flow = $data['flow_refund_no'] ?? null;
        $original = $data['flow_order_no'] ?? null;
        $amount = $data['refund_amount'] ?? null;
        $merchant = $data['mch_refund_no'] ?? null;
        $currency = $data['refund_currency'] ?? null;
        $method = $order->getPayment()?->getMethod();
        $store = (int)$order->getStoreId();
        if (!is_string($flow) || !preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $flow)
            || !is_string($original) || $original === '' || !is_string($merchant) || $merchant === ''
            || !is_int($amount) || $amount < 1 || $amount > $this->amounts->orderAmount($order)
            || ($data['mch_order_no'] ?? null) !== $order->getIncrementId()
            || $currency !== $order->getOrderCurrencyCode()
            || !in_array($method, [Direct::METHOD_CODE, Checkout::METHOD_CODE], true)
        ) {
            throw new \DomainException('Invalid refund identity, currency or amount.');
        }
        $key = self::PREFIX . $flow;
        if ($this->recorded($order, $key, $amount, $original)) {
            return;
        }

        // Network requests must not hold the order lock.
        $confirmed = $this->client->queryRefund($flow, $method, $store);
        if (($confirmed['refund_status'] ?? null) !== 'SUCCESS'
            || ($confirmed['flow_refund_no'] ?? null) !== $flow
            || ($confirmed['mch_refund_no'] ?? null) !== $merchant
            || ($confirmed['refund_currency'] ?? null) !== $currency
            || ($confirmed['refund_amount'] ?? null) !== $amount
            || ($confirmed['flow_order_no'] ?? $original) !== $original
            || ($confirmed['mch_order_no'] ?? $order->getIncrementId()) !== $order->getIncrementId()
        ) {
            throw new \DomainException('Conflux has not confirmed this refund.');
        }

        $id = (int)$order->getId();
        $this->mutex->execute($id, function () use ($id, $store, $method, $data, $key, $original, $currency, $amount) {
            $current = $this->orders->create()->load($id);
            if (!$current->getId() || $current->getIncrementId() !== $data['mch_order_no']
                || (int)$current->getStoreId() !== $store || $current->getPayment()?->getMethod() !== $method
                || $current->getOrderCurrencyCode() !== $currency
            ) {
                throw new \DomainException('Order changed during refund verification.');
            }
            if ($this->recorded($current, $key, $amount, $original)) {
                return;
            }
            $this->payments->assertRefundableCapture($current, $original);
            $this->credit($current, $key, $amount);
        });
    }

    private function recorded(Order $order, string $key, int $amount, string $original): bool
    {
        if ($original !== $order->getPayment()->getAdditionalInformation('conflux_captured_flow')) {
            throw new \DomainException('Refund requires a matching local capture.');
        }
        foreach ($order->getCreditmemosCollection() as $memo) {
            if ($memo->getTransactionId() === $key) {
                if ((int)$memo->getState() !== Creditmemo::STATE_REFUNDED
                    || $this->amounts->toMinorUnits((float)$memo->getGrandTotal(), $order->getOrderCurrencyCode()) !== $amount
                ) {
                    throw new \DomainException('Existing refund has a conflicting amount or state.');
                }
                return true;
            }
        }
        return false;
    }

    private function credit(Order $order, string $key, int $amount): void
    {
        $currency = $order->getOrderCurrencyCode();
        $total = $this->amounts->orderAmount($order);
        $prior = 0;
        foreach ($order->getCreditmemosCollection() as $memo) {
            if (!str_starts_with((string)$memo->getTransactionId(), self::PREFIX)
                || (int)$memo->getState() !== Creditmemo::STATE_REFUNDED
            ) {
                throw new \DomainException('Review existing Magento credits before importing a refund.');
            }
            $prior += $this->amounts->toMinorUnits((float)$memo->getGrandTotal(), $currency);
        }
        if (!$order->canCreditmemo() || $prior + $amount > $total
            || $prior !== $this->amounts->toMinorUnits((float)$order->getTotalRefunded(), $currency)
        ) {
            throw new \DomainException('Conflux refund exceeds or conflicts with the Magento balance.');
        }

        if ($prior + $amount === $total) {
            // Refund remaining item quantities once. Offset earlier amount-only credits.
            $params = ['adjustment_negative' => (float)$order->getBaseTotalRefunded()];
        } else {
            // No SKU allocation is provided. Never guess returned quantities for a partial refund.
            $params = [
                'qtys' => array_fill_keys(array_keys($order->getItemsCollection()->getItems()), 0),
                'shipping_amount' => 0,
                'adjustment_positive' => round((float)$order->getBaseGrandTotal() * $amount / $total, 2),
            ];
        }
        $memo = $this->memos->createByOrder($order, $params);
        $baseAfter = round((float)$order->getBaseTotalRefunded() + (float)$memo->getBaseGrandTotal(), 4);
        if ($this->amounts->toMinorUnits((float)$memo->getGrandTotal(), $currency) !== $amount
            || round((float)$memo->getGrandTotal(), 4) !== round((float)$order->getGrandTotal() * $amount / $total, 4)
            || (float)$memo->getBaseGrandTotal() <= 0 || $baseAfter > (float)$order->getBaseTotalPaid()
            || ($prior + $amount === $total && $baseAfter !== (float)$order->getBaseTotalPaid())
            || ($prior + $amount < $total && ((float)$memo->getTotalQty() > 0 || $baseAfter >= (float)$order->getBaseTotalPaid()))
        ) {
            throw new \DomainException('Magento cannot represent the verified Conflux refund exactly.');
        }
        $memo->setTransactionId($key);
        $memo->setPaymentRefundDisallowed(true);
        $memo->addComment(__('Conflux refund %1 verified.', substr($key, strlen(self::PREFIX))), false, false);
        $saved = $this->management->refund($memo, true);
        if (!$saved->getEntityId() || $saved->getTransactionId() !== $key
            || $this->amounts->toMinorUnits((float)$order->getTotalRefunded(), $currency) !== $prior + $amount
        ) {
            throw new \RuntimeException('Conflux credit memo was not recorded correctly.');
        }
    }
}
