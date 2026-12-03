<?php

namespace App\Services\Ops;

use App\Models\Integration;
use App\Services\Messaging\AfricasTalkingSms;
use App\Services\Messaging\WhatsAppCloud;

/** Sends each adapter to the code that speaks its provider's API; anything else goes through the generic JSON driver. */
class ProviderDriver implements IntegrationDriver
{
    public function execute(Integration $i, string $action, array $payload, array $secrets, string $idempotencyKey): array
    {
        return match ($i->adapter) {
            'sms_africastalking' => $action === 'send' ? (new AfricasTalkingSms)->send($i, $payload, $secrets) : throw new IntegrationDecline('Unsupported action.', 'BAD_ACTION'),
            'whatsapp_cloud' => $action === 'send' ? (new WhatsAppCloud)->send($i, $payload, $secrets) : throw new IntegrationDecline('Unsupported action.', 'BAD_ACTION'),
            default => (new HttpJsonDriver)->execute($i, $action, $payload, $secrets, $idempotencyKey),
        };
    }

    public function ping(Integration $i, array $secrets): array
    {
        return match ($i->adapter) {
            'sms_africastalking' => (new AfricasTalkingSms)->ping($i, $secrets),
            'whatsapp_cloud' => (new WhatsAppCloud)->ping($i, $secrets),
            default => (new HttpJsonDriver)->ping($i, $secrets),
        };
    }
}
