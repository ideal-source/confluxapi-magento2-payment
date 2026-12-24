<?php

declare(strict_types=1);

namespace Conflux\Payment\Model;

use Magento\Framework\Exception\LocalizedException;

/** A confirmed conflict requires review, distinct from a transient failure to retrieve history. */
class PaymentReviewException extends LocalizedException
{
}
