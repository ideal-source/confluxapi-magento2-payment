<?php

declare(strict_types=1);

namespace Conflux\Payment\Setup\Patch\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\NonTransactionableInterface;

/** Only touch Conflux's legacy JSON keys. Never transfer stored card data into PHP or logs. */
class RemoveLegacyCardData implements DataPatchInterface, NonTransactionableInterface
{
    public function __construct(private readonly ResourceConnection $resources)
    {
    }

    public function apply(): self
    {
        $this->clean('checkout', 'quote_payment', 'payment_id');
        $this->clean('sales', 'sales_order_payment', 'entity_id');
        return $this;
    }

    private function clean(string $resource, string $name, string $id): void
    {
        $db = $this->resources->getConnection($resource);
        $table = $db->quoteIdentifier($this->resources->getTableName($name));
        $paths = "'$.conflux_card_number', '$.conflux_cvv', '$.conflux_expiry_month', '$.conflux_expiry_year'";
        $after = 0;
        // Include carts whose owner switched payment methods. Skip unmodified rows.
        while ($ids = $db->fetchCol(
            "SELECT $id FROM $table WHERE $id > ? AND
                CASE WHEN JSON_VALID(additional_information)
                    THEN JSON_CONTAINS_PATH(additional_information, 'one', $paths) ELSE 0 END
                ORDER BY $id LIMIT 500",
            [$after]
        )) {
            $after = (int)end($ids);
            $db->update($this->resources->getTableName($name), [
                'additional_information' => new \Zend_Db_Expr("JSON_REMOVE(additional_information, $paths)"),
            ], ["$id IN (?)" => $ids]);
        }
        if ($db->fetchOne(
            "SELECT $id FROM $table WHERE NOT JSON_VALID(additional_information)
                AND (additional_information LIKE '%conflux_card_number%' OR additional_information LIKE '%conflux_cvv%')
                LIMIT 1"
        )) {
            throw new \RuntimeException("Malformed legacy Conflux payment metadata in $name requires manual review.");
        }
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
