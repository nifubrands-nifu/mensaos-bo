<?php

namespace App\Services\Ops;

use App\Models\Integration;

/** Talks to the outside service. Throw IntegrationTransportError when the call may not have been processed, IntegrationDecline for a business "no". */
interface IntegrationDriver
{
    /** @param array<string, string> $secrets name => plain value @return array{ref?: string, message?: string} */
    public function execute(Integration $i, string $action, array $payload, array $secrets, string $idempotencyKey): array;

    /** @param array<string, string> $secrets @return array{ok: bool, message: string} */
    public function ping(Integration $i, array $secrets): array;
}
