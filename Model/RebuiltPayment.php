<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Model\Api\Client;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\OrderStatusHistoryRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\OrderMutexInterface;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\ResourceModel\Order\Payment as PaymentResource;

class RebuiltPayment
{
    private const CONFLUX = [Checkout::METHOD_CODE, Direct::METHOD_CODE];
    private const SQUARE = ['square_payment', 'squareup_payment', 'square'];

    public function __construct(
        private readonly OrderFactory $factory,
        private readonly OrderResource $resource,
        private readonly PaymentResource $payments,
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderStatusHistoryRepositoryInterface $history,
        private readonly Client $client,
        private readonly PaymentHistory $transactions,
        private readonly PaymentResult $result,
        private readonly LockManagerInterface $locks,
        private readonly OrderMutexInterface $mutex
    ) {
    }

    public static function isCandidate(Order $target): bool
    {
        return $target->getRelationParentId() && !$target->getRelationChildId()
            && in_array($target->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)
            && in_array($target->getStatus(), PaymentResult::PENDING_STATUSES, true)
            && in_array($target->getPayment()?->getMethod(), array_merge(self::CONFLUX, self::SQUARE), true);
    }

    public function verify(int $id, string $flow): array
    {
        return $this->inspect($id, $flow)[0];
    }

    public function confirm(int $id, string $flow, array $preview, string $operator, bool $squareChecked): void
    {
        if (($preview['id'] ?? null) !== $id || ($preview['flow'] ?? null) !== $flow || trim($operator) === '') {
            throw new LocalizedException(__('Verify this order and Flow again.'));
        }
        if ($preview['square'] && !$squareChecked) {
            throw new LocalizedException(__('Check Square for payments and authorizations before continuing.'));
        }

        // Never wait on the gateway while holding Magento locks. Repeat all remote checks on submit.
        [$latest, $data] = $this->inspect($id, $flow);
        if ($latest !== $preview) {
            throw new LocalizedException(__('The order or payment changed. Verify it again.'));
        }
        $key = PaymentResult::flowLockKey($flow);
        if (!$this->locks->lock($key, 5)) {
            throw new LocalizedException(__('This Conflux Flow is busy. Try again.'));
        }
        try {
            $sourceId = $latest['source_id'];
            $apply = function () use ($id, $sourceId, $data, $latest, $operator): void {
                // Both order rows are locked before the first consistent read. Avoid repository-cached orders.
                $db = $this->resource->getConnection();
                $db->fetchCol($db->select()->from($this->payments->getMainTable(), 'entity_id')
                    ->where('parent_id IN (?)', [$sourceId, $id])->forUpdate(true));
                $source = $this->load($sourceId);
                $target = $this->load($id);
                $this->checkOrders($source, $target);
                if ($this->details($source, $target, $data) !== $latest) {
                    throw new LocalizedException(__('The order or payment changed. Verify it again.'));
                }
                $this->book($source, $target, $latest, $operator);
            };
            // OrderMutex uses the sales connection. The outer commit includes both orders and the invoice.
            $this->mutex->execute($sourceId, fn() => $this->mutex->execute($id, $apply));
        } finally {
            $this->locks->unlock($key);
        }
    }

    private function inspect(int $id, string $flow): array
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $flow)) {
            throw new LocalizedException(__('Enter a valid Conflux Flow number.'));
        }
        $target = $this->load($id);
        $source = $this->load((int)$target->getRelationParentId());
        $this->checkOrders($source, $target);
        $method = $source->getPayment()->getMethod();
        $store = (int)$source->getStoreId();
        $data = $this->client->queryFlow($flow, $method, $store);
        $details = $this->details($source, $target, $data);
        $this->transactions->check($data, $method, $store, (string)$source->getCreatedAt());
        return [$details, $data];
    }

    private function load(int $id): Order
    {
        $order = $this->factory->create();
        if ($id > 0) {
            $this->resource->load($order, $id);
        }
        if (!$order->getId() || !$order->getPayment() || $order->getPaymentsCollection()->count() !== 1) {
            throw new LocalizedException(__('A linked order with exactly one payment record is required.'));
        }
        return $order;
    }

    private function details(Order $source, Order $target, array $data): array
    {
        if (($data['trade_status'] ?? null) !== 'SUCCESS'
            || ($data['mch_order_no'] ?? null) !== $source->getIncrementId()
        ) {
            throw new LocalizedException(__('Conflux did not confirm a successful payment for the original order.'));
        }
        $last = $source->getPayment()->getAdditionalInformation('conflux_last_notification');
        if (isset($last['data']['flow_order_no']) && $last['data']['flow_order_no'] !== $data['flow_order_no']) {
            throw new LocalizedException(__('The original order references a different Flow.'));
        }
        try {
            $this->result->validateRebuiltSource($source, $data);
        } catch (\DomainException $e) {
            throw new LocalizedException(__('Check the original Flow, amount, currency and any previous booking.'), $e);
        }
        $previous = $target->getPayment()->getMethod();
        return [
            'id' => (int)$target->getId(), 'target' => $target->getIncrementId(),
            'source_id' => (int)$source->getId(), 'original' => $source->getIncrementId(),
            'store' => (int)$source->getStoreId(), 'flow' => $data['flow_order_no'],
            'amount' => $source->getGrandTotal(), 'currency' => $source->getOrderCurrencyCode(),
            'base_amount' => $source->getBaseGrandTotal(), 'base_currency' => $source->getBaseCurrencyCode(),
            'method' => $source->getPayment()->getMethod(), 'previous' => $previous,
            'square' => in_array($previous, self::SQUARE, true),
            'wallet' => (string)($data['payment_method'] ?? 'NONE'),
        ];
    }

    private function checkOrders(Order $source, Order $target): void
    {
        if (!self::isCandidate($target) || !$source->isCanceled() || $source->getRelationParentId()
            || !in_array($source->getPayment()->getMethod(), self::CONFLUX, true)
            || (int)$source->getId() >= (int)$target->getId()
            || (int)$target->getRelationParentId() !== (int)$source->getId()
            || $target->getRelationParentRealId() !== $source->getIncrementId()
            || (int)$source->getRelationChildId() !== (int)$target->getId()
            || $source->getRelationChildRealId() !== $target->getIncrementId()
            || ($target->getOriginalIncrementId() && $target->getOriginalIncrementId() !== $source->getIncrementId())
            || (int)$target->getStoreId() !== (int)$source->getStoreId()
            || $target->getOrderCurrencyCode() !== $source->getOrderCurrencyCode()
            || $target->getBaseCurrencyCode() !== $source->getBaseCurrencyCode()
            || (float)$target->getGrandTotal() !== (float)$source->getGrandTotal()
            || (float)$target->getBaseGrandTotal() !== (float)$source->getBaseGrandTotal()
            || (float)$target->getBaseGrandTotal() <= 0 || (float)$target->getGrandTotal() <= 0
        ) {
            throw new LocalizedException(__('Check the canceled Conflux original, rebuild links, store, amounts and currencies.'));
        }

        $db = $this->resource->getConnection();
        $sibling = $db->select()->from($this->resource->getMainTable(), 'entity_id')
            ->where('relation_parent_id = ?', $source->getId())->where('entity_id <> ?', $target->getId())->limit(1);
        $activity = $db->select()->from($this->resource->getTable('sales_payment_transaction'), 'transaction_id')
            ->where('order_id IN (?)', [$source->getId(), $target->getId()])->limit(1);
        $payment = $target->getPayment();
        if ($db->fetchOne($sibling) || $db->fetchOne($activity) || !$target->canInvoice()
            || (float)$target->getTotalCanceled() !== 0.0 || $payment->getLastTransId()
            || $payment->getAdditionalData() || $payment->getCcLast4() || $payment->getCcNumberEnc()
            || $payment->getCcStatus() || $payment->getCcType() || $payment->getCcOwner()
            || array_diff_key((array)$payment->getAdditionalInformation(), ['method_title' => true])
        ) {
            throw new LocalizedException(__('Another rebuild or payment attempt exists. Review both orders manually.'));
        }
        foreach ([$source, $target] as $order) {
            $p = $order->getPayment();
            if ($order->hasInvoices() || $order->hasShipments() || $order->hasCreditmemos()
                || $p->getAdditionalInformation('conflux_rebuilt_order_id') || $p->getAdditionalInformation('conflux_rebuilt_flow')
                || $p->getAdditionalInformation('conflux_captured_flow') || $p->getCcTransId() || $p->getCcApproval()
                || (float)$order->getPaymentAuthorizationAmount() !== 0.0 || $order->getPaymentAuthExpiration()
            ) {
                throw new LocalizedException(__('Existing payment or fulfillment activity requires manual review.'));
            }
            foreach (['total_paid', 'total_invoiced', 'total_refunded', 'amount_paid', 'amount_authorized',
                      'amount_refunded', 'amount_paid_online', 'amount_refunded_online'] as $field) {
                $model = str_starts_with($field, 'total_') ? $order : $p;
                if ((float)$model->getData($field) !== 0.0 || (float)$model->getData('base_' . $field) !== 0.0) {
                    throw new LocalizedException(__('Existing payment or fulfillment activity requires manual review.'));
                }
            }
        }
    }

    private function book(Order $source, Order $target, array $details, string $operator): void
    {
        $flow = $details['flow'];
        $payment = $target->getPayment();
        $payment->setMethod($details['method'])->unsMethodInstance();
        $payment->unsAdditionalInformation('method_title');
        $payment->setAdditionalInformation('conflux_original_order', $source->getIncrementId());
        $payment->setAdditionalInformation('conflux_previous_method', $details['previous']);
        $payment->setAdditionalInformation('conflux_rebuilt_flow', $flow);
        $payment->setAdditionalInformation('conflux_confirmed_by', $operator);
        $payment->setAdditionalInformation('conflux_square_checked', $details['square']);
        $this->result->recordCapture($target, $flow);
        $note = __('Conflux Flow %1 from #%2 booked on #%3 by %4. Previous method: %5.',
            $flow, $source->getIncrementId(), $target->getIncrementId(), $operator, $details['previous']);
        $target->addCommentToStatusHistory($note)->setIsCustomerNotified(false);
        $this->orders->save($target);

        // Saving the canceled order itself can change its state. Save only its payment marker and private history.
        $original = $source->getPayment();
        $original->setAdditionalInformation('conflux_rebuilt_order_id', (int)$target->getId());
        $original->setAdditionalInformation('conflux_rebuilt_flow', $flow);
        $this->payments->save($original);
        $this->history->save($source->addCommentToStatusHistory($note)->setIsCustomerNotified(false));
    }
}
