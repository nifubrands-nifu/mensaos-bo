<?php

namespace App\Services\Ops;

/**
 * What each kind of adapter declares: operations, auth method, capabilities, version, offline behaviour, the settings it needs
 * and the secrets it needs. A capability is never assumed: a payment adapter may not refund, a fiscal one may not cancel.
 * `idempotent` operations can be repeated safely after a transport failure; the others must be reconciled first.
 */
class IntegrationCatalog
{
    public static function all(): array
    {
        return [
            'payment_card' => ['kind' => 'Payment', 'name' => 'Card payments', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['authorize' => false, 'capture' => false, 'refund' => false, 'status' => true, 'webhook' => true],
                'capabilities' => ['authorize', 'capture', 'refund', 'status', 'webhook'], 'offline' => 'Not available offline: the till offers cash or another approved method.',
                'settings' => ['base_url' => 'https URL of the provider', 'merchant_id' => 'Merchant id'], 'secrets' => ['api_key' => 'API key', 'webhook_secret' => 'Webhook signing secret']],
            'payment_mobile' => ['kind' => 'Payment', 'name' => 'Mobile money', 'version' => '1.0', 'auth' => 'oauth_client',
                'operations' => ['authorize' => false, 'status' => true, 'refund' => false, 'webhook' => true],
                'capabilities' => ['authorize', 'status', 'webhook'], 'offline' => 'Not available offline.',
                'settings' => ['base_url' => 'https URL of the provider', 'shortcode' => 'Shortcode / till number'], 'secrets' => ['client_id' => 'Client id', 'client_secret' => 'Client secret']],
            'fiscal' => ['kind' => 'Fiscalization', 'name' => 'Fiscal device / tax authority', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['submit' => false, 'status' => true],
                'capabilities' => ['submit', 'status'], 'offline' => 'Receipts queue on the till and are submitted when the link returns.',
                'settings' => ['base_url' => 'https URL of the service', 'taxpayer_pin' => 'Taxpayer PIN'], 'secrets' => ['api_key' => 'API key']],
            'accounting_export' => ['kind' => 'Accounting', 'name' => 'Accounting export', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['export_journal' => true], 'capabilities' => ['export_journal'], 'offline' => 'Not time critical: exports wait.',
                'settings' => ['base_url' => 'https URL of the service', 'company' => 'Company id'], 'secrets' => ['api_key' => 'API key']],
            'payroll_export' => ['kind' => 'Payroll', 'name' => 'Payroll export', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['export_run' => true], 'capabilities' => ['export_run'], 'offline' => 'Not time critical.',
                'settings' => ['base_url' => 'https URL of the service'], 'secrets' => ['api_key' => 'API key']],
            'messaging' => ['kind' => 'Messaging', 'name' => 'SMS / email gateway', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['send' => false, 'status' => true], 'capabilities' => ['send', 'status'], 'offline' => 'Messages wait in the queue.',
                'settings' => ['base_url' => 'https URL of the service', 'sender' => 'Sender name'], 'secrets' => ['api_key' => 'API key']],
            'sms' => ['kind' => 'Messaging', 'name' => 'SMS gateway (guest confirmations)', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['send' => false, 'status' => true], 'capabilities' => ['send', 'status'], 'offline' => 'Messages wait in the queue and are sent when the service is reachable.',
                'settings' => ['base_url' => 'https URL of the service', 'sender' => 'Sender name or short code'], 'secrets' => ['api_key' => 'API key']],
            'whatsapp' => ['kind' => 'Messaging', 'name' => 'WhatsApp Business (guest confirmations)', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['send' => false, 'status' => true], 'capabilities' => ['send', 'status'], 'offline' => 'Messages wait in the queue and are sent when the service is reachable.',
                'settings' => ['base_url' => 'https URL of the service', 'sender' => 'Business number or id'], 'secrets' => ['api_key' => 'Access token']],
            'sms_africastalking' => ['kind' => 'Messaging', 'name' => 'SMS: Africa\'s Talking', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['send' => false], 'capabilities' => ['send'], 'offline' => 'Messages wait in the queue and are sent when the service is reachable.',
                'settings' => ['username' => 'Africa\'s Talking username (type sandbox while testing)', 'sender' => 'Sender ID or short code (type - for none)', 'country_code' => 'Dialling code for local numbers, e.g. 254'], 'secrets' => ['api_key' => 'API key']],
            'whatsapp_cloud' => ['kind' => 'Messaging', 'name' => 'WhatsApp Business Cloud API', 'version' => '1.0', 'auth' => 'bearer',
                'operations' => ['send' => false], 'capabilities' => ['send', 'template'], 'offline' => 'Messages wait in the queue and are sent when the service is reachable.',
                'settings' => ['phone_number_id' => 'Phone number id (from Meta)', 'language' => 'Template language, e.g. en', 'country_code' => 'Dialling code for local numbers, e.g. 254'], 'secrets' => ['access_token' => 'Permanent access token']],
            'delivery' => ['kind' => 'Delivery aggregator', 'name' => 'Delivery aggregator', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['accept_order' => false, 'status' => true, 'webhook' => true], 'capabilities' => ['accept_order', 'status', 'webhook'], 'offline' => 'Orders cannot arrive offline.',
                'settings' => ['base_url' => 'https URL of the service', 'store_id' => 'Store id'], 'secrets' => ['api_key' => 'API key', 'webhook_secret' => 'Webhook signing secret']],
            'pms' => ['kind' => 'Hotel PMS', 'name' => 'Room charge (PMS)', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['post_charge' => false, 'lookup_guest' => true], 'capabilities' => ['post_charge', 'lookup_guest'], 'offline' => 'Room charge is not offered offline.',
                'settings' => ['base_url' => 'https URL of the service', 'property' => 'Property code'], 'secrets' => ['api_key' => 'API key']],
            'loyalty' => ['kind' => 'Loyalty', 'name' => 'External loyalty', 'version' => '1.0', 'auth' => 'api_key',
                'operations' => ['lookup' => true, 'earn' => false, 'redeem' => false], 'capabilities' => ['lookup', 'earn', 'redeem'], 'offline' => 'Only the cached eligibility is used offline.',
                'settings' => ['base_url' => 'https URL of the service'], 'secrets' => ['api_key' => 'API key']],
            'device_agent' => ['kind' => 'Device', 'name' => 'Printer / scale / scanner agent', 'version' => '1.0', 'auth' => 'shared_key',
                'operations' => ['print' => true, 'status' => true], 'capabilities' => ['print', 'status'], 'offline' => 'Runs on the site network; works offline.',
                'settings' => ['base_url' => 'https URL of the agent'], 'secrets' => ['shared_key' => 'Shared key']],
        ];
    }

    public static function get(string $adapter): ?array
    {
        return self::all()[$adapter] ?? null;
    }
}
