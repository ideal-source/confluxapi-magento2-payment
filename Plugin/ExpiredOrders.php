<?php

declare(strict_types=1);

namespace Conflux\Payment\Plugin;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\PaymentResult;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Model\CronJob\CleanExpiredOrders;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

class ExpiredOrders
{
    private bool $cleaning = false;

    public function __construct(
        private readonly OrderFactory $orderFactory,
        private readonly OrderResource $resource,
        private readonly Client $client,
        private readonly PaymentResult $result,
        private readonly LoggerInterface $logger
    ) {
    }

    /** Keep Magento's store-specific expiry selection and scope the cancel hook to this job. */
    public function aroundExecute(CleanExpiredOrders $subject, callable $proceed): void
    {
        $previous = $this->cleaning;
        $this->cleaning = true;
        try {
            $proceed();
        } finally {
            $this->cleaning = $previous;
        }
    }

    public function aroundCancel(OrderManagementInterface $subject, callable $proceed, $id): bool
    {
        if (!$this->cleaning) {
            return $proceed($id);
        }

        $order = $this->orderFactory->create();
        $this->resource->load($order, $id);
        $method = $order->getPayment()?->getMethod();
        if (!in_array($method, [Checkout::METHOD_CODE, Direct::METHOD_CODE], true)) {
            return $proceed($id);
        }
        if ($order->getStatus() !== Order::STATE_PENDING_PAYMENT) {
            return false;
        }

        try {
            // Never hold the sales row lock while waiting on the gateway.
            $data = $this->client->queryPayment((string)$order->getIncrementId(), $method, (int)$order->getStoreId());
            if (($data['trade_status'] ?? null) === 'PENDING') {
                return false;
            }
            return $this->result->applyExpiry($order, $data, $proceed);
        } catch (\Throwable $e) {
            $this->logger->warning('Conflux expiry deferred for order {order}: {reason}', [
                'order' => $order->getIncrementId(),
                'reason' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
