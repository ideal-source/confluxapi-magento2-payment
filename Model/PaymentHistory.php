<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Model\Api\Client;
use Magento\Framework\Exception\LocalizedException;

class PaymentHistory
{
    public function __construct(private readonly Client $client)
    {
    }

    /** The payment query alone does not report refunds, disputes or warnings. */
    public function check(array $payment, string $method, int $storeId, string $createdAt): void
    {
        $start = strtotime($createdAt . ' UTC') * 1000;
        $end = (int)floor(microtime(true) * 1000) + 1;
        $completed = $payment['complete_time'] ?? $end - 1;
        if ($start <= 0 || $start >= $end || !is_int($completed) || $completed <= 0 || $completed >= $end) {
            throw new LocalizedException(__('Invalid Conflux payment dates. Review the transaction manually.'));
        }

        $start = min($start, $completed);
        $deadline = microtime(true) + 20;
        while ($start < $end) {
            $until = min($end, $start + 31 * 86400000);
            foreach (['REFUND', 'CHARGEBACK', 'CHARGEBACK_WARNING'] as $type) {
                $params = ['type' => $type, 'created_since' => $start, 'created_until' => $until, 'page_size' => 200];
                if ($type === 'CHARGEBACK') {
                    $params['dispute_stage'] = 'ALL';
                }
                $seen = [];
                do {
                    if (microtime(true) >= $deadline) {
                        throw new LocalizedException(__('Conflux history check timed out. Review the transaction manually.'));
                    }
                    $page = $this->client->transactions($params, $method, $storeId);
                    if (($page['type'] ?? null) !== $type || !is_bool($page['has_more'] ?? null)
                        || !is_array($page['records'] ?? null) || !array_is_list($page['records'])
                    ) {
                        throw new \DomainException('Invalid Conflux transaction page.');
                    }
                    foreach ($page['records'] as $record) {
                        if (($record['type'] ?? null) !== $type || !is_string($record['flow_order_no'] ?? null)
                            || $record['flow_order_no'] === '' || !is_string($record['mch_order_no'] ?? null)
                            || $record['mch_order_no'] === ''
                        ) {
                            throw new \DomainException('Incomplete Conflux transaction history.');
                        }
                        if (($record['flow_order_no'] === $payment['flow_order_no']
                            || $record['mch_order_no'] === $payment['mch_order_no'])
                            && ($type !== 'REFUND' || ($record['status'] ?? null) !== 'FAILED')
                        ) {
                            throw new PaymentReviewException(__('Conflux reports a refund, dispute or warning. Review it manually.'));
                        }
                    }
                    if ($page['has_more']) {
                        $cursor = $page['next_cursor'] ?? null;
                        if (!is_string($cursor) || $cursor === '' || isset($seen[$cursor]) || !$page['records']) {
                            throw new \DomainException('Incomplete Conflux pagination.');
                        }
                        $seen[$cursor] = true;
                        $params['cursor'] = $cursor;
                    }
                } while ($page['has_more']);
            }
            $start = $until;
        }
    }
}
