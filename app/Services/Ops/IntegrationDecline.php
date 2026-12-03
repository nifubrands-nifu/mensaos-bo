<?php

namespace App\Services\Ops;

use RuntimeException;

/** The service answered and said no (invalid, declined, not allowed). Retrying will not change it. */
class IntegrationDecline extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'DECLINED')
    {
        parent::__construct($message);
    }
}
