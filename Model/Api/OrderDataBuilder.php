<?php

declare(strict_types=1);

namespace Conflux\Payment\Model\Api;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\Data\OrderAddressInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderItemInterface;
use Magento\Store\Model\ScopeInterface;

class OrderDataBuilder
{
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function buildBasePayload(OrderInterface $order, string $methodCode): array
    {
        $storeId = (int)$order->getStoreId();

        return [
            'mch_no' => $this->getConfig($methodCode, 'mch_no', $storeId),
            'gateway_no' => $this->getConfig($methodCode, 'gateway_no', $storeId),
            'mch_order_no' => (string)$order->getIncrementId(),
            'amount' => $this->orderAmount($order),
            'currency' => (string)$order->getOrderCurrencyCode(),
        ];
    }

    public function buildCustomer(?OrderAddressInterface $address): array
    {
        if (!$address) {
            return [];
        }

        return [
            'email' => (string)$address->getEmail(),
            'country' => (string)$address->getCountryId(),
            'first_name' => (string)$address->getFirstname(),
            'last_name' => (string)$address->getLastname(),
            'phone' => (string)$address->getTelephone(),
        ];
    }

    public function buildAddress(?OrderAddressInterface $address): array
    {
        if (!$address) {
            return [];
        }

        $street = $address->getStreet();

        return [
            'first_name' => (string)$address->getFirstname(),
            'last_name' => (string)$address->getLastname(),
            'email' => (string)$address->getEmail(),
            'phone' => (string)$address->getTelephone(),
            'country' => (string)$address->getCountryId(),
            'state' => (string)($address->getRegionCode() ?: $address->getRegion()),
            'city' => (string)$address->getCity(),
            'address_line1' => (string)($street[0] ?? ''),
            'address_line2' => (string)($street[1] ?? ''),
            'postal_code' => (string)$address->getPostcode(),
        ];
    }

    public function buildLineItems(OrderInterface $order): array
    {
        $items = [];
        $currency = (string)$order->getOrderCurrencyCode();

        foreach ($order->getAllVisibleItems() as $item) {
            if (!$item instanceof OrderItemInterface) {
                continue;
            }

            $items[] = [
                'name' => (string)$item->getName(),
                'quantity' => (int)$item->getQtyOrdered(),
                'sku' => (string)$item->getSku(),
                'unit_amount' => $this->toMinorUnits((float)$item->getPriceInclTax(), $currency),
                'total_amount' => $this->toMinorUnits((float)$item->getRowTotalInclTax(), $currency),
            ];
        }

        return $items;
    }

    public function buildCustomParams(OrderInterface $order, string $source): array
    {
        return [
            'source' => $source,
            'magento_order_id' => (string)$order->getEntityId(),
        ];
    }

    public function getConfig(string $methodCode, string $field, int $storeId): string
    {
        return (string)$this->scopeConfig->getValue(
            'payment/' . $methodCode . '/' . $field,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function toMinorUnits(float $amount, string $currency): int
    {
        return (int)round($amount * $this->multiplier($currency));
    }

    /** The payable total must be representable exactly, both at checkout and on notification. */
    public function orderAmount(OrderInterface $order): int
    {
        $currency = (string)$order->getOrderCurrencyCode();
        $total = round((float)$order->getGrandTotal(), 4);
        $amount = $this->toMinorUnits($total, $currency);
        if ($amount <= 0 || (float)($amount / $this->multiplier($currency)) !== $total) {
            throw new LocalizedException(__('Invalid order total for Conflux currency %1.', $currency));
        }

        return $amount;
    }

    /** Conflux API currency precision table (appendix/currency-precision). */
    private function multiplier(string $currency): int
    {
        return match (strtoupper($currency)) {
            'AFN', 'ALL', 'AMD', 'ANG', 'AOA', 'AWG', 'AZN', 'BAM', 'BBD', 'BGN', 'BIF', 'BMD',
            'BND', 'BOB', 'BSD', 'BTN', 'BWP', 'BYN', 'BZD', 'CDF', 'CLP', 'CNH', 'CRC', 'CUP',
            'CVE', 'DJF', 'DOP', 'DZD', 'ERN', 'ETB', 'FJD', 'FKP', 'FOK', 'GEL', 'GGP', 'GHS',
            'GIP', 'GMD', 'GNF', 'GTQ', 'GYD', 'HNL', 'HRK', 'HTG', 'IMP', 'IRR', 'ISK', 'JEP',
            'JMD', 'JPY', 'KGS', 'KHR', 'KID', 'KMF', 'KRW', 'KYD', 'KZT', 'LAK', 'LBP', 'LKR',
            'LRD', 'LSL', 'MAD', 'MDL', 'MGA', 'MKD', 'MMK', 'MNT', 'MOP', 'MRU', 'MUR', 'MVR',
            'MWK', 'MZN', 'NAD', 'NIO', 'NPR', 'PAB', 'PGK', 'PYG', 'QAR', 'RON', 'RSD', 'RWF',
            'SBD', 'SCR', 'SDG', 'SHP', 'SLE', 'SOS', 'SRD', 'SSP', 'STN', 'SYP', 'SZL', 'TJS',
            'TMT', 'TOP', 'TTD', 'TVD', 'TZS', 'UAH', 'UGX', 'UYU', 'UZS', 'VES', 'VND', 'VUV',
            'WST', 'XAF', 'XCD', 'XDR', 'XOF', 'XPF', 'YER', 'ZMW', 'ZWL' => 1,
            'AED', 'ARS', 'AUD', 'BDT', 'BRL', 'CAD', 'CHF', 'CNY', 'COP', 'CZK', 'DKK', 'EGP',
            'EUR', 'GBP', 'HKD', 'HUF', 'IDR', 'ILS', 'INR', 'KES', 'MXN', 'MYR', 'NGN', 'NOK',
            'NZD', 'PEN', 'PHP', 'PKR', 'PLN', 'RUB', 'SAR', 'SEK', 'SGD', 'THB', 'TRY', 'TWD',
            'USD', 'ZAR' => 100,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 1000,
            'CLF' => 10000,
            default => throw new LocalizedException(__('Unsupported Conflux currency %1.', $currency)),
        };
    }
}
