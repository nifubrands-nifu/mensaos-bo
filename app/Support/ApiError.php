<?php

namespace App\Support;

use RuntimeException;

/** A deliberate API refusal: HTTP status, a stable machine code and a plain message. */
class ApiError extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode, public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public function body(): array
    {
        return ['ok' => false, 'error' => $this->getMessage(), 'code' => $this->errorCode] + $this->extra;
    }
}
