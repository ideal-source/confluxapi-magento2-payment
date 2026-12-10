<?php

declare(strict_types=1);

namespace Conflux\Payment\Controller\Adminhtml\Order;

use Conflux\Payment\Model\RebuiltPayment;
use Magento\Backend\App\Action;
use Magento\Backend\Model\Auth\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Reconcile extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Conflux_Payment::confirm_rebuilt';

    public function __construct(
        Action\Context $context,
        private readonly RebuiltPayment $rebuilt,
        private readonly Session $session,
        private readonly JsonFactory $json,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        $request = $this->getRequest();
        $admin = $this->session->getUser();
        if (!$admin || !$admin->getId() || !$this->_isAllowed() || !$this->_authorization->isAllowed('Magento_Sales::actions_view')
            || !$this->_formKeyValidator->validate($request)
        ) {
            return $result->setHttpResponseCode(403)->setData(['success' => false]);
        }
        $id = (int)filter_var($request->getPost('order_id'), FILTER_VALIDATE_INT);
        $flow = $request->getPost('flow');
        $action = $request->getPost('operation');
        $key = 'conflux_rebuilt_preview';
        $pending = $this->session->getData($key);
        $this->session->unsetData($key);
        try {
            if ($id <= 0 || !is_string($flow) || $flow === '') {
                throw new LocalizedException(__('Enter a valid Conflux Flow number.'));
            }
            if ($action === 'verify') {
                $details = $this->rebuilt->verify($id, $flow);
                $token = bin2hex(random_bytes(24));
                $this->session->setData($key, [
                    'token' => $token, 'expires' => time() + 300, 'details' => $details, 'user' => $admin->getId(),
                ]);
                $message = __('Original #%1 → rebuilt #%2. Flow %3, %4 %5, %6, SUCCESS. No active refund, dispute or warning found.',
                    $details['original'], $details['target'], $flow, $details['currency'], $details['amount'], $details['wallet']);
                return $result->setData([
                    'success' => true, 'token' => $token, 'message' => (string)$message, 'square' => $details['square'],
                ]);
            }
            if ($action !== 'confirm' || !$pending || $pending['expires'] < time()
                || $pending['user'] !== $admin->getId() || $pending['token'] !== $request->getPost('token')
            ) {
                throw new LocalizedException(__('Verify this order and Flow again.'));
            }
            $this->rebuilt->confirm(
                $id,
                $flow,
                $pending['details'],
                $admin->getUserName() . ' (#' . $admin->getId() . ')',
                $request->getPost('square_checked') === '1'
            );
            return $result->setData(['success' => true]);
        } catch (LocalizedException $e) {
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            $this->logger->error('Conflux rebuild check failed for order {id}: {error}', [
                'id' => $id, 'error' => $e->getMessage(),
            ]);
            $message = (string)__('Unable to verify or save the payment. Check order history and Conflux logs before retrying.');
        }
        return $result->setData(['success' => false, 'message' => $message]);
    }
}
