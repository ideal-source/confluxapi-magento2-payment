<?php

declare(strict_types=1);

namespace Conflux\Payment\Controller\Notify;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\PaymentResult;
use Conflux\Payment\Model\RefundResult;
use Conflux\Payment\Model\PaymentReviewException;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Sales\Model\OrderFactory;
use Psr\Log\LoggerInterface;

class Index implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RawFactory $rawFactory,
        private readonly Json $json,
        private readonly Client $client,
        private readonly OrderFactory $orderFactory,
        private readonly PaymentResult $paymentResult,
        private readonly RefundResult $refundResult,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): Raw
    {
        $result = $this->rawFactory->create();
        $body = (string)$this->request->getContent();

        try {
            $notification = $this->json->unserialize($body);
        } catch (\InvalidArgumentException) {
            return $result->setHttpResponseCode(400)->setContents('invalid json');
        }

        if (!is_array($notification) || !in_array($notification['notify_type'] ?? '', ['PAYMENT', 'REFUND'], true)) {
            return $result->setContents('success');
        }

        // Only data_raw is covered by the HMAC. Never post the unsigned data copy.
        try {
            $data = $this->json->unserialize($notification['data_raw'] ?? '');
        } catch (\InvalidArgumentException | \TypeError) {
            return $result->setHttpResponseCode(400)->setContents('invalid data');
        }
        $incrementId = $data['mch_order_no'] ?? '';

        if (!is_string($incrementId) || $incrementId === '') {
            return $result->setHttpResponseCode(400)->setContents('missing order');
        }

        $order = $this->orderFactory->create()->loadByIncrementId($incrementId);
        if (!$order->getEntityId()) {
            return $result->setHttpResponseCode(404)->setContents('order not found');
        }

        $methodCode = (string)$order->getPayment()->getMethod();
        if (!in_array($methodCode, [Checkout::METHOD_CODE, Direct::METHOD_CODE], true)) {
            return $result->setHttpResponseCode(400)->setContents('invalid method');
        }

        if (!$this->client->verifyNotification($notification, $methodCode, (int)$order->getStoreId())) {
            return $result->setHttpResponseCode(401)->setContents('invalid sign');
        }

        $notification['data'] = $data;
        try {
            // notify_type is outside the signature. Never treat a refund payload as a payment.
            if ($notification['notify_type'] === 'REFUND') {
                $this->refundResult->notify($order, $data);
            } elseif (isset($data['refund_status']) || isset($data['flow_refund_no'])) {
                throw new \DomainException('Unexpected refund data in a payment notification.');
            } else {
                $this->paymentResult->apply($order, $notification);
            }
        } catch (\DomainException | PaymentReviewException $e) {
            $this->logger->warning('Conflux order {order}: {reason}', [
                'order' => $incrementId,
                'reason' => $e->getMessage(),
            ]);
            return $result->setHttpResponseCode(409)->setContents('payment conflict');
        } catch (\Throwable $e) {
            $this->logger->error('Conflux payment save failed for order {order} ({type})', [
                'order' => $incrementId,
                'type' => get_class($e),
            ]);
            return $result->setHttpResponseCode(500)->setContents('payment save failed');
        }

        return $result->setContents('success');
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
