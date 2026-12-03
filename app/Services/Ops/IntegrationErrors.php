<?php

namespace App\Services\Ops;

use RuntimeException;

/** Could not reach the service, or the answer was lost: the request may or may not have been processed. */
class IntegrationTransportError extends RuntimeException {}

/** The service answered and said no (invalid, declined, not allowed). Retrying will not change it. */
class IntegrationDecline extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'DECLINED')
    {
        parent::__construct($message);
    }
}
