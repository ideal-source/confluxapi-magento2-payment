<?php

declare(strict_types=1);

namespace Conflux\Payment\Plugin;

use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\PaymentResult;
use Magento\Checkout\Controller\Onepage\Success;
use Magento\Checkout\Model\Session;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Store\Model\StoreManagerInterface;

class GuardSuccess
{
    public function __construct(
        private readonly Session $session,
        private readonly StoreManagerInterface $stores,
        private readonly PaymentResult $result,
        private readonly RedirectFactory $redirects
    ) {
    }

    /** Also guard old return URLs before the native controller clears the quote and dispatches success. */
    public function aroundExecute(Success $subject, callable $proceed): ResultInterface
    {
        $order = $this->session->getLastRealOrder();
        if ($order && $order->getId()
            && in_array($order->getPayment()?->getMethod(), [Checkout::METHOD_CODE, Direct::METHOD_CODE], true)
            && ((int)$order->getId() !== (int)$this->session->getLastOrderId()
                || (int)$order->getStoreId() !== (int)$this->stores->getStore()->getId()
                || $this->result->checkoutStatus((int)$order->getId(), false) !== 'SUCCESS')
        ) {
            return $this->redirects->create()->setPath('conflux/checkout/status', ['ref' => $order->getId()]);
        }
        return $proceed();
    }
}
