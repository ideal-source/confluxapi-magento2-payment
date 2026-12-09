<?php

declare(strict_types=1);

namespace Conflux\Payment\Cron;

use Conflux\Payment\Model\Checkout;
use Conflux\Payment\Model\Direct;
use Conflux\Payment\Model\PaymentResult;
use Magento\Framework\FlagManager;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Psr\Log\LoggerInterface;

class ReconcilePayments
{
    private const CURSOR = 'conflux_reconcile_before_id';
    private const BATCH_SIZE = 50;
    private const TIME_BUDGET_SECONDS = 30;

    public function __construct(
        private readonly OrderResource $resource,
        private readonly PaymentResult $result,
        private readonly FlagManager $flags,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $deadline = microtime(true) + self::TIME_BUDGET_SECONDS;
        $before = (int)$this->flags->getFlagData(self::CURSOR);
        $ids = $this->candidates($before);
        if (!$ids && $before) {
            $ids = $this->candidates(0);
        }

        // Advance even on timeouts or pending payments so one batch cannot starve the next.
        $last = 0;
        foreach ($ids as $index => $id) {
            if ($index >= self::BATCH_SIZE || ($last && microtime(true) >= $deadline)) {
                break;
            }
            $last = (int)$id;
            try {
                $this->result->reconcilePending($last);
            } catch (\Throwable $e) {
                $this->logger->warning('Conflux reconciliation deferred for order ID {id}: {reason}', [
                    'id' => $last,
                    'reason' => $e->getMessage(),
                ]);
            }
        }

        $next = $last === (int)end($ids) ? 0 : $last;
        if ($next !== $before) {
            $this->flags->saveFlag(self::CURSOR, $next);
        }
    }

    private function candidates(int $before): array
    {
        $db = $this->resource->getConnection();
        $select = $db->select()
            ->from(['o' => $this->resource->getMainTable()], ['entity_id'])
            ->join(['p' => $this->resource->getTable('sales_order_payment')], 'p.parent_id = o.entity_id', [])
            ->where('p.method IN (?)', [Checkout::METHOD_CODE, Direct::METHOD_CODE])
            ->where('o.state IN (?)', [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT])
            ->where('o.status IN (?)', PaymentResult::PENDING_STATUSES)
            ->where('o.created_at <= UTC_TIMESTAMP() - INTERVAL 5 MINUTE')
            ->where('o.created_at > UTC_TIMESTAMP() - INTERVAL 24 HOUR')
            ->where('COALESCE(o.total_paid, 0) = 0 AND COALESCE(o.total_invoiced, 0) = 0')
            ->where('o.relation_parent_id IS NULL AND o.relation_parent_real_id IS NULL')
            ->order('o.entity_id DESC')
            ->limit(self::BATCH_SIZE + 1);
        if ($before) {
            $select->where('o.entity_id < ?', $before);
        }

        return $db->fetchCol($select);
    }
}
