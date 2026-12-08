<?php

namespace App\Services;

use RuntimeException;

class StripeApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 502,
        public readonly ?string $stripeCode = null,
    ) {
        parent::__construct($message, $httpStatus);
    }
}
