<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Conflux\Payment\Block\Info\Direct as DirectInfoBlock;
use Magento\Framework\DataObject;
use Magento\Payment\Model\Method\AbstractMethod;

class Direct extends AbstractMethod
{
    public const METHOD_CODE = 'conflux_direct';

    /**
     * @var string
     */
    protected $_code = self::METHOD_CODE;

    /**
     * @var string
     */
    protected $_infoBlockType = DirectInfoBlock::class;

    /**
     * @var bool
     */
    protected $_isOffline = false;

    /**
     * @var bool
     */
    protected $_canAuthorize = true;

    /**
     * @var bool
     */
    protected $_canCapture = true;

    /**
     * @var string[]
     */
    private array $cardAdditionalFields = [
        'card_type',
        'browser_screen_height',
        'browser_screen_width',
        'browser_user_agent',
        'browser_time_zone',
        'browser_language',
    ];

    public function assignData(DataObject $data)
    {
        parent::assignData($data);

        $additionalData = $data->getData('additional_data');
        if ($additionalData instanceof DataObject) {
            $additionalData = $additionalData->getData();
        }

        if (!is_array($additionalData)) {
            return $this;
        }

        $info = $this->getInfoInstance();
        foreach (['card_number', 'cvv', 'expiry_month', 'expiry_year', 'attempt_hash', 'card_number_masked'] as $key) {
            $info->unsAdditionalInformation('conflux_' . $key);
        }
        foreach ($this->cardAdditionalFields as $field) {
            if (is_scalar($additionalData[$field] ?? null)) {
                $info->setAdditionalInformation('conflux_' . $field, $additionalData[$field]);
            }
        }

        $attempt = $additionalData['attempt'] ?? null;
        if (is_string($attempt) && preg_match('/^[a-f0-9]{32}$/D', $attempt)) {
            $info->setAdditionalInformation('conflux_attempt_hash', hash('sha256', $attempt));
        }
        $last = $additionalData['card_last4'] ?? null;
        if (is_string($last) && preg_match('/^\d{4}$/D', $last)) {
            $info->setAdditionalInformation('conflux_card_number_masked', '****' . $last);
        }

        return $this;
    }

    public static function maskCardNumber(string $cardNumber): string
    {
        $cardNumber = preg_replace('/\D+/', '', $cardNumber) ?: '';

        if ($cardNumber === '') {
            return '';
        }

        return str_repeat('*', max(strlen($cardNumber) - 4, 0)) . substr($cardNumber, -4);
    }
}
