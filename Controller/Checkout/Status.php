<?php

declare(strict_types=1);

namespace Conflux\Payment\Controller\Checkout;

use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\PaymentResult;
use Magento\Checkout\Model\Session;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\View\Result\PageFactory;
use Magento\Store\Model\StoreManagerInterface;

class Status implements HttpGetActionInterface
{
    public function __construct(
        private readonly Session $session,
        private readonly RequestInterface $request,
        private readonly StoreManagerInterface $stores,
        private readonly PaymentResult $result,
        private readonly RedirectFactory $redirects,
        private readonly PageFactory $pages
    ) {
    }

    public function execute(): ResultInterface
    {
        $order = $this->session->getLastRealOrder();
        $ref = $this->request->getParam('ref');
        $status = 'UNKNOWN';
        // The URL never selects an order. A different tab or an expired session must not settle it.
        if (is_string($ref) && $order && $order->getId() && (string)$order->getId() === $ref
            && (int)$order->getStoreId() === (int)$this->stores->getStore()->getId()
            && (int)$this->session->getLastOrderId() === (int)$order->getId()
            && in_array($order->getPayment()?->getMethod(), [Direct::METHOD_CODE, Checkout::METHOD_CODE], true)
        ) {
            $status = $this->result->checkoutStatus((int)$order->getId());
            if ($status === 'SUCCESS' || $status === 'FAILED') {
                $path = $status === 'SUCCESS' ? 'checkout/onepage/success' : 'checkout/onepage/failure';
                return $this->redirects->create()->setPath($path);
            }
        }

        $page = $this->pages->create();
        $page->getConfig()->getTitle()->set(__('Payment status'));
        $page->getLayout()->getBlock('conflux.status')->setData('status', $status)
            ->setData('ref', $status === 'PENDING' ? $ref : null);
        return $page;
    }
}
