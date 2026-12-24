<?php

declare(strict_types=1);

namespace Conflux\Payment\Model\Direct;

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

    public function start(OrderInterface $order, array $post): array
    {
        $payload = $this->payloadBuilder->build($order, $post);
        $this->result->beginInitialization(
            $order,
            $post['attempt'] ?? null,
            substr($payload['card_details']['card_number'], -4)
        );
        return $this->client->createPayment($payload, (int)$order->getStoreId());
    }
}
