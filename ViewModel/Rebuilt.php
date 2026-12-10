<?php

declare(strict_types=1);

namespace Conflux\Payment\ViewModel;

use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\RebuiltPayment;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;

class Rebuilt implements ArgumentInterface
{
    public function __construct(private readonly OrderRepositoryInterface $orders)
    {
    }

    /** Null hides the action. An empty string allows lookup when the initial response was lost. */
    public function originalFlow(Order $target): ?string
    {
        if (!RebuiltPayment::isCandidate($target)) {
            return null;
        }
        try {
            $source = $this->orders->get((int)$target->getRelationParentId());
        } catch (NoSuchEntityException $e) {
            return null;
        }
        $payment = $source->getPayment();
        if (!$source->isCanceled() || !$payment || (int)$source->getRelationChildId() !== (int)$target->getId()
            || (int)$source->getStoreId() !== (int)$target->getStoreId()
            || !in_array($payment->getMethod(), [Checkout::METHOD_CODE, Direct::METHOD_CODE], true)
        ) {
            return null;
        }
        $response = $payment->getAdditionalInformation('conflux_response');
        return (string)($response['flow_order_no'] ?? $payment->getLastTransId());
    }
}
