<?php

declare(strict_types=1);

namespace Conflux\Payment\Cron;

use Conflux\Payment\Model\Api\Client;
use Conflux\Payment\Model\Api\OrderDataBuilder;
use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\RefundResult;
use Magento\Framework\FlagManager;
use Magento\Sales\Model\OrderFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class ReconcileRefunds
{
    public function __construct(
        private readonly StoreManagerInterface $stores,
        private readonly OrderDataBuilder $config,
        private readonly FlagManager $flags,
        private readonly OrderResource $resource,
        private readonly OrderFactory $orders,
        private readonly Client $client,
        private readonly RefundResult $refunds,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->stores->getStores() as $store) {
            $id = (int)$store->getId();
            foreach ([Direct::METHOD_CODE, Checkout::METHOD_CODE] as $method) {
                if (!$this->config->getConfig($method, 'active', $id)) {
                    continue;
                }
                try {
                    $this->scan($id, $method);
                } catch (\Throwable $e) {
                    $this->logger->warning('Conflux refund scan deferred for store {store} {method} ({type})', [
                        'store' => $id, 'method' => $method, 'type' => get_class($e),
                    ]);
                }
            }
        }
    }

    /** The API filters on application time. Revisit recent applications to catch delayed confirmations. */
    private function scan(int $store, string $method): void
    {
        $flag = 'conflux_refunds_' . $method . '_' . $store;
        $params = $this->flags->getFlagData($flag);
        $now = time() * 1000;
        if (!is_array($params) || ($params['created_until'] ?? 0) < $now - 86400000) {
            $params = [
                'type' => 'REFUND', 'created_since' => $now - 7 * 86400000,
                'created_until' => $now, 'page_size' => 50,
            ];
        }
        $page = $this->client->transactions($params, $method, $store);
        if (($page['type'] ?? '') !== 'REFUND' || !is_bool($page['has_more'] ?? null)
            || !is_array($page['records'] ?? null) || !array_is_list($page['records'])
        ) {
            throw new \DomainException('Invalid refund history.');
        }

        $db = $this->resource->getConnection();
        foreach ($page['records'] as $record) {
            $number = $record['mch_order_no'] ?? null;
            if (($record['type'] ?? '') !== 'REFUND' || ($record['status'] ?? '') !== 'SUCCESS'
                || !is_string($number) || $number === ''
            ) {
                continue;
            }
            $id = $db->fetchOne($db->select()->from($this->resource->getMainTable(), 'entity_id')
                ->where('store_id = ?', $store)->where('increment_id = ?', $number));
            if (!$id) {
                continue;
            }
            try {
                $order = $this->orders->create();
                $this->resource->load($order, $id);
                if ($order->getPayment()?->getMethod() === $method && (float)$order->getTotalPaid() > 0) {
                    $this->refunds->apply($order, $record);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Review Conflux refund for order ID {id} ({type})', [
                    'id' => $id, 'type' => get_class($e),
                ]);
            }
        }
        if ($page['has_more']) {
            $cursor = $page['next_cursor'] ?? null;
            if (!is_string($cursor) || $cursor === '' || $cursor === ($params['cursor'] ?? null) || !$page['records']) {
                throw new \DomainException('Incomplete refund history.');
            }
            $params['cursor'] = $cursor;
            $this->flags->saveFlag($flag, $params);
        } elseif (isset($params['cursor'])) {
            $this->flags->saveFlag($flag, []);
        }
    }
}
