<?php

declare(strict_types=1);

namespace Conflux\Payment\Model\Checkout;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\PaymentResult;
use Magento\Sales\Api\Data\OrderInterface;

class PaymentStarter
{
    public function __construct(
        private readonly PaymentResult $result,
        private readonly Client $client,
        private readonly PayloadBuilder $payloadBuilder
    ) {
    }

    public function start(OrderInterface $order): array
    {
        $payload = $this->payloadBuilder->build($order);
        $this->result->beginInitialization($order);
        return $this->client->createCheckout($payload, (int)$order->getStoreId());
    }
}
