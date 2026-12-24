<?php

declare(strict_types=1);

namespace Conflux\Payment\Controller\Direct;

use Conflux\Payment\Model\Api\PaymentRedirectHandler;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\Direct\PaymentStarter;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;

class Start implements HttpPostActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly Validator $formKey,
        private readonly CheckoutSession $checkoutSession,
        private readonly RedirectFactory $redirectFactory,
        private readonly ManagerInterface $messageManager,
        private readonly PaymentStarter $paymentStarter,
        private readonly PaymentRedirectHandler $redirectHandler
    ) {
    }

    public function execute(): Redirect
    {
        $resultRedirect = $this->redirectFactory->create();
        if (!$this->formKey->validate($this->request)) {
            return $resultRedirect->setPath('checkout/onepage/failure');
        }
        $order = $this->checkoutSession->getLastRealOrder();

        if (!$order || !$order->getEntityId()) {
            $this->messageManager->addErrorMessage(__('We could not find the order for Conflux direct payment.'));
            return $resultRedirect->setPath('checkout/cart');
        }

        if ($order->getPayment()->getMethod() !== Direct::METHOD_CODE) {
            $this->messageManager->addErrorMessage(__('The order is not using Conflux direct payment.'));
            return $resultRedirect->setPath('checkout/onepage/failure');
        }

        try {
            $response = $this->paymentStarter->start($order, $this->request->getPostValue());
        } catch (\Exception $exception) {
            return $this->redirectHandler->redirectFromFailure($order, $exception);
        }

        return $this->redirectHandler->redirectFromResponse($order, $response);
    }
}
