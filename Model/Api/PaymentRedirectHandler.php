<?php

declare(strict_types=1);

namespace Conflux\Payment\Model\Api;

use Conflux\Payment\Model\PaymentResult;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Psr\Log\LoggerInterface;

class PaymentRedirectHandler
{
    public function __construct(
        private readonly RedirectFactory $redirectFactory,
        private readonly UrlInterface $urls,
        private readonly PaymentResult $paymentResult,
        private readonly LoggerInterface $logger
    ) {
    }

    public function redirectFromResponse(OrderInterface $order, array $response): Redirect
    {
        return $this->finish($order, $response, null);
    }

    public function redirectFromFailure(OrderInterface $order, \Exception $failure): Redirect
    {
        return $this->finish($order, [], $failure);
    }

    private function finish(OrderInterface $order, array $response, ?\Exception $failure): Redirect
    {
        $resultRedirect = $this->redirectFactory->create();
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $nextAction = is_array($data['next_action'] ?? null) ? $data['next_action'] : [];
        $redirectUrl = $this->getRedirectUrl($data, $nextAction, $response);

        try {
            $paid = $this->paymentResult->finishInitialization($order, $failure ? null : $data);
            if (!$paid && !$failure && $redirectUrl !== ''
                && !in_array($data['trade_status'] ?? null, ['SUCCESS', 'FAILED'], true)
            ) {
                return $resultRedirect->setUrl($redirectUrl);
            }
        } catch (\Throwable $e) {
            $failure = $e;
        }

        if ($failure) {
            $this->logger->warning('Conflux initialization requires verification for order {order} ({type})', [
                'order' => $order->getIncrementId(), 'type' => get_class($failure),
            ]);
        }

        // Even a synchronous success must pass the same accounting checks as a browser return.
        return $resultRedirect->setPath('conflux/checkout/status', ['ref' => $order->getEntityId()]);
    }

    private function getRedirectUrl(array $data, array $nextAction, array $response): string
    {
        foreach ([
            $nextAction['url'] ?? null,
            $data['three_ds_url'] ?? null,
            $nextAction['qr_code'] ?? null,
            $data['checkout_url'] ?? null,
            $data['redirect_url'] ?? null,
            $response['checkout_url'] ?? null,
            $response['redirect_url'] ?? null,
        ] as $url) {
            if (!is_scalar($url)) {
                continue;
            }

            $url = trim((string)$url);
            if (!filter_var($url, FILTER_VALIDATE_URL) || str_contains($url, '\\')
                || parse_url($url, PHP_URL_USER) !== null
            ) {
                continue;
            }
            // A local development checkout may use HTTP only between two loopback origins.
            $loopback = ['localhost', '127.0.0.1', '[::1]'];
            if (str_starts_with($url, 'https://')
                || (str_starts_with($url, 'http://')
                    && in_array(parse_url($url, PHP_URL_HOST), $loopback, true)
                    && in_array(parse_url($this->urls->getBaseUrl(), PHP_URL_HOST), $loopback, true))
            ) {
                return $url;
            }
        }

        return '';
    }
}
