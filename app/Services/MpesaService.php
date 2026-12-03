<?php

namespace App\Services;

use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * M-Pesa money coming in, kept in one place. Safaricom can only call a public address, and the till sits in the restaurant, so every callback lands
 * here: STK push results (the till asked the guest's phone) and C2B payments (the guest paid the paybill or till number on their own). The till
 * then asks this service whether a bill's money has arrived, and claims it once. A receipt code can be claimed by one bill only.
 * Safaricom will not accept callback addresses containing words like "mpesa", so the hook paths are neutral.
 */
class MpesaService
{
    private const KEY = 'mpesa';

    /** @return array<string, mixed> never includes the secrets */
    public function settings(): array
    {
        $s = Setting::get(self::KEY) ?: [];

        return ['enabled' => (bool) ($s['enabled'] ?? false), 'environment' => ($s['environment'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox', 'shortcode' => (string) ($s['shortcode'] ?? ''),
            'qr_enabled' => (bool) ($s['qr_enabled'] ?? false), 'qr_type' => in_array($s['qr_type'] ?? '', ['BG', 'PB'], true) ? $s['qr_type'] : 'BG', 'merchant_name' => (string) ($s['merchant_name'] ?? ''),
            'hook_token' => (string) ($s['hook_token'] ?? ''), 'has_keys' => ! empty($s['consumer_key']) && ! empty($s['consumer_secret']), 'has_passkey' => ! empty($s['passkey']), 'registered_at' => $s['registered_at'] ?? null, 'registered_note' => $s['registered_note'] ?? null];
    }

    private function raw(): array
    {
        return Setting::get(self::KEY) ?: [];
    }

    public function token(): string
    {
        $s = $this->raw();
        if (empty($s['hook_token'])) {
            $s['hook_token'] = Str::random(32);
            Setting::put(self::KEY, $s);
        }

        return (string) $s['hook_token'];
    }

    public function urls(): array
    {
        $base = rtrim((string) config('app.url'), '/').'/api/hooks/pay/'.$this->token();

        return ['stk' => $base.'/stk', 'c2b_confirmation' => $base.'/c2b-confirm', 'c2b_validation' => $base.'/c2b-validate'];
    }

    public function save(User $by, array $in): void
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $s = $this->raw();
        $code = trim((string) ($in['shortcode'] ?? ''));
        if ($code !== '' && ! preg_match('/^\d{4,10}$/', $code)) {
            throw ValidationException::withMessages(['shortcode' => 'The shortcode is the paybill or till number: 4 to 10 digits.']);
        }
        $s['shortcode'] = $code;
        $s['environment'] = ($in['environment'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox';
        $s['enabled'] = ! empty($in['enabled']);
        $s['qr_enabled'] = ! empty($in['qr_enabled']);
        $s['qr_type'] = ($in['qr_type'] ?? 'BG') === 'PB' ? 'PB' : 'BG';
        $s['merchant_name'] = mb_substr(trim((string) ($in['merchant_name'] ?? '')), 0, 26);
        foreach (['consumer_key', 'consumer_secret', 'passkey'] as $k) {
            if (trim((string) ($in[$k] ?? '')) !== '') {
                $s[$k] = Crypt::encryptString(trim((string) $in[$k]));
            }
        }
        $s['hook_token'] = $s['hook_token'] ?? Str::random(32);
        Setting::put(self::KEY, $s);
        Audit::record('mpesa.settings', 'mpesa', null, null, ['enabled' => $s['enabled'], 'environment' => $s['environment'], 'shortcode' => $code, 'qr' => $s['qr_enabled'], 'keys_changed' => trim((string) ($in['consumer_key'] ?? '')) !== '' || trim((string) ($in['consumer_secret'] ?? '')) !== '' || trim((string) ($in['passkey'] ?? '')) !== '']);
    }

    public function rotateToken(User $by): void
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $s = $this->raw();
        $s['hook_token'] = Str::random(32);
        $s['registered_at'] = null;
        Setting::put(self::KEY, $s);
        Audit::record('mpesa.token_rotated', 'mpesa');
    }

    public function valid(string $token): bool
    {
        $s = $this->raw();

        return ! empty($s['hook_token']) && hash_equals((string) $s['hook_token'], $token);
    }

    private static function mask(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);

        return strlen($d) >= 9 ? substr($d, 0, 4).'•••'.substr($d, -3) : ($d !== '' ? '•••' : null);
    }

    private static function when(mixed $v): \Illuminate\Support\Carbon
    {
        $v = (string) $v;
        try {
            return preg_match('/^\d{14}$/', $v) ? \Illuminate\Support\Carbon::createFromFormat('YmdHis', $v, 'Africa/Nairobi')->utc() : now();
        } catch (Throwable) {
            return now();
        }
    }

    // ------------------------------------------------------------ what Safaricom tells us

    /** A C2B confirmation. The same TransID twice is one row. */
    public function recordC2b(array $in): MpesaTransaction
    {
        $id = mb_substr(trim((string) ($in['TransID'] ?? '')), 0, 40);
        if ($id === '') {
            throw new ApiError('No transaction id.', 'BAD_REQUEST', 422);
        }
        $existing = MpesaTransaction::where('trans_id', $id)->first();
        if ($existing) {
            return $existing;
        }
        $name = trim(implode(' ', array_filter([$in['FirstName'] ?? null, $in['MiddleName'] ?? null, $in['LastName'] ?? null])));

        try {
            return MpesaTransaction::create(['kind' => 'c2b', 'trans_id' => $id, 'shortcode' => mb_substr((string) ($in['BusinessShortCode'] ?? ''), 0, 20), 'amount_cents' => (int) round(((float) ($in['TransAmount'] ?? 0)) * 100),
                'phone_masked' => self::mask($in['MSISDN'] ?? null), 'payer' => $name !== '' ? mb_substr($name, 0, 80) : null, 'bill_ref' => self::normRef((string) ($in['BillRefNumber'] ?? '')) ?: null,
                'trans_time' => self::when($in['TransTime'] ?? null), 'status' => 'received']);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return MpesaTransaction::where('trans_id', $id)->firstOrFail();
        }
    }

    /** The result of an STK push, one row per CheckoutRequestID. */
    public function recordStk(array $body): ?MpesaTransaction
    {
        $cb = $body['Body']['stkCallback'] ?? null;
        $crid = is_array($cb) ? (string) ($cb['CheckoutRequestID'] ?? '') : '';
        if ($crid === '') {
            return null;
        }
        $meta = [];
        foreach ((array) ($cb['CallbackMetadata']['Item'] ?? []) as $i) {
            if (isset($i['Name'])) {
                $meta[$i['Name']] = $i['Value'] ?? null;
            }
        }
        $ok = (string) ($cb['ResultCode'] ?? '') === '0';
        $row = MpesaTransaction::where('checkout_request_id', $crid)->first();
        if ($row && $row->status !== 'failed') {
            return $row;   // a repeated callback
        }
        $data = ['kind' => 'stk', 'checkout_request_id' => $crid, 'amount_cents' => (int) round(((float) ($meta['Amount'] ?? 0)) * 100), 'phone_masked' => self::mask((string) ($meta['PhoneNumber'] ?? '')),
            'trans_time' => self::when($meta['TransactionDate'] ?? null), 'status' => $ok ? 'received' : 'failed', 'failure' => $ok ? null : mb_substr((string) ($cb['ResultDesc'] ?? 'Failed'), 0, 200)];
        if ($ok && ! empty($meta['MpesaReceiptNumber'])) {
            $data['trans_id'] = mb_substr((string) $meta['MpesaReceiptNumber'], 0, 40);
        }
        try {
            return $row ? tap($row)->update($data) : MpesaTransaction::create($data);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return MpesaTransaction::where('checkout_request_id', $crid)->first();
        }
    }

    public static function normRef(string $ref): string
    {
        return mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $ref) ?? '');
    }

    // ------------------------------------------------------------ what the till asks

    /** @return array<string, mixed> */
    public function relay(): array
    {
        $s = $this->settings();

        return ['enabled' => $s['enabled'], 'shortcode' => $s['shortcode'], 'environment' => $s['environment'], 'stk_url' => $this->urls()['stk'], 'qr_enabled' => $s['qr_enabled'] && $s['enabled'] && $s['has_keys'] && $s['merchant_name'] !== ''];
    }

    /** @return array<string, mixed>|null */
    public function shape(?MpesaTransaction $t): ?array
    {
        return $t ? ['trans_id' => $t->trans_id, 'kind' => $t->kind, 'status' => $t->status, 'amount_cents' => (int) $t->amount_cents, 'bill_ref' => $t->bill_ref, 'phone' => $t->phone_masked, 'payer' => $t->payer,
            'at' => $t->trans_time?->toIso8601String(), 'failure' => $t->failure, 'order_ref' => $t->order_ref] : null;
    }

    public function lookupStk(string $checkoutRequestId): ?array
    {
        return $this->shape(MpesaTransaction::where('checkout_request_id', $checkoutRequestId)->first());
    }

    /** Unclaimed C2B money for a bill reference. @return list<array<string, mixed>> */
    public function findByRef(string $ref): array
    {
        $ref = self::normRef($ref);

        return $ref === '' ? [] : MpesaTransaction::where('kind', 'c2b')->where('bill_ref', $ref)->where('status', 'received')->where('trans_time', '>', now()->subDays(2))->orderBy('trans_time')->get()->map(fn ($t) => $this->shape($t))->all();
    }

    /**
     * Unclaimed C2B money of exactly this amount that arrived since a time, with no account reference or this one. A till QR (buy goods) often comes
     * back without the reference, so the amount and the time are what link it. @return list<array<string, mixed>>
     */
    public function findByAmount(int $amountCents, \Illuminate\Support\Carbon $since, string $ref = ''): array
    {
        $ref = self::normRef($ref);

        return MpesaTransaction::where('kind', 'c2b')->where('status', 'received')->where('amount_cents', $amountCents)->where('trans_time', '>=', $since->copy()->subMinute())
            ->where(fn ($q) => $q->whereNull('bill_ref')->when($ref !== '', fn ($w) => $w->orWhere('bill_ref', $ref)))->orderBy('trans_time')->limit(5)->get()->map(fn ($t) => $this->shape($t))->all();
    }

    public function findByCode(string $code): ?array
    {
        $code = mb_strtoupper(trim($code));

        return $code === '' ? null : $this->shape(MpesaTransaction::where('trans_id', $code)->first());
    }

    /** Match a receipt to a bill, once. The same bill asking again gets the same answer; another bill is refused. */
    public function claim(Site $site, string $transId, string $orderRef): array
    {
        return DB::transaction(function () use ($site, $transId, $orderRef) {
            $t = MpesaTransaction::where('trans_id', mb_strtoupper(trim($transId)))->lockForUpdate()->first();
            if (! $t) {
                throw new ApiError('No M-Pesa payment with that code has been received yet.', 'NOT_FOUND', 404);
            }
            if ($t->status === 'failed') {
                throw new ApiError('That M-Pesa payment failed.', 'FAILED', 409);
            }
            if ($t->status === 'claimed') {
                if ($t->order_ref === $orderRef && (int) $t->site_id === (int) $site->id) {
                    return $this->shape($t);
                }
                throw new ApiError('That M-Pesa code has already been used for another bill.', 'ALREADY_CLAIMED', 409);
            }
            $t->update(['status' => 'claimed', 'site_id' => $site->id, 'order_ref' => mb_substr($orderRef, 0, 40), 'claimed_at' => now()]);
            Audit::record('mpesa.claimed', 'mpesa', $t->trans_id, null, ['amount_cents' => (int) $t->amount_cents, 'order_ref' => $orderRef], null, $site->id);

            return $this->shape($t->refresh());
        });
    }

    // ------------------------------------------------------------ registering with Safaricom

    /** Tells Safaricom where to send C2B payments. Needs the keys and shortcode saved first. @return array{ok: bool, message: string} */
    public function registerUrls(User $by): array
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $s = $this->raw();
        if (empty($s['consumer_key']) || empty($s['consumer_secret']) || empty($s['shortcode'])) {
            return ['ok' => false, 'message' => 'Save the shortcode and the consumer key and secret first.'];
        }
        $base = ($s['environment'] ?? 'sandbox') === 'live' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
        try {
            $tok = Http::timeout(20)->withBasicAuth(Crypt::decryptString($s['consumer_key']), Crypt::decryptString($s['consumer_secret']))->get($base.'/oauth/v1/generate', ['grant_type' => 'client_credentials']);
            if (! $tok->successful() || ! $tok->json('access_token')) {
                return $this->registered($s, false, 'Safaricom rejected the consumer key and secret.');
            }
            $u = $this->urls();
            $r = Http::timeout(20)->withToken($tok->json('access_token'))->post($base.'/mpesa/c2b/v2/registerurl', ['ShortCode' => $s['shortcode'], 'ResponseType' => 'Completed', 'ConfirmationURL' => $u['c2b_confirmation'], 'ValidationURL' => $u['c2b_validation']]);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Could not reach Safaricom just now. Try again.'];
        }
        $ok = $r->successful() && (string) $r->json('ResponseCode') === '0';

        return $this->registered($s, $ok, $ok ? 'Registered with Safaricom.' : (string) ($r->json('errorMessage') ?: $r->json('ResponseDescription') ?: 'Safaricom did not accept the addresses.'));
    }

    /**
     * A Safaricom dynamic QR for one payment: the guest scans it in the M-PESA app and the amount and till are filled in. The money then arrives like any
     * C2B payment. @return array{image: string, ref: string}
     */
    public function qr(int $amountCents, string $ref): array
    {
        $s = $this->raw();
        $cfg = $this->settings();
        if (! $cfg['enabled'] || ! $cfg['qr_enabled'] || empty($s['consumer_key']) || empty($s['consumer_secret']) || $cfg['shortcode'] === '' || $cfg['merchant_name'] === '') {
            throw new ApiError('M-Pesa QR is not switched on. Set the shortcode, keys and merchant name, and switch QR on, in the Back Office.', 'NOT_ENABLED', 409);
        }
        if ($amountCents < 100) {
            throw new ApiError('The amount is too small for a QR payment.', 'BAD_AMOUNT', 422);
        }
        $base = $cfg['environment'] === 'live' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
        try {
            $tok = Http::timeout(15)->withBasicAuth(Crypt::decryptString($s['consumer_key']), Crypt::decryptString($s['consumer_secret']))->get($base.'/oauth/v1/generate', ['grant_type' => 'client_credentials']);
            if (! $tok->successful() || ! $tok->json('access_token')) {
                throw new ApiError('Safaricom rejected the consumer key and secret.', 'SAFARICOM', 502);
            }
            $r = Http::timeout(20)->withToken($tok->json('access_token'))->post($base.'/mpesa/qrcode/v1/generate', [
                'MerchantName' => $cfg['merchant_name'], 'RefNo' => self::normRef($ref), 'Amount' => $amountCents % 100 === 0 ? (string) intdiv($amountCents, 100) : number_format($amountCents / 100, 2, '.', ''),
                'TrxCode' => $cfg['qr_type'], 'CPI' => $cfg['shortcode'], 'Size' => '300',
            ]);
        } catch (ApiError $e) {
            throw $e;
        } catch (Throwable) {
            throw new ApiError('Could not reach Safaricom just now. Try again.', 'SAFARICOM', 502);
        }
        $img = (string) $r->json('QRCode');
        if (! $r->successful() || $img === '') {
            throw new ApiError((string) ($r->json('errorMessage') ?: $r->json('ResponseDescription') ?: 'Safaricom did not make a QR code.'), 'SAFARICOM', 502);
        }
        Audit::record('mpesa.qr', 'mpesa', null, null, ['amount_cents' => $amountCents, 'ref' => self::normRef($ref)]);

        return ['image' => $img, 'ref' => self::normRef($ref)];
    }

    // ------------------------------------------------------------ asking a guest's phone to pay (STK push)

    /** The STK push can be used when M-Pesa is on and the shortcode, keys and Lipa na M-Pesa passkey are saved. */
    public function stkReady(): bool
    {
        $c = $this->settings();

        return $c['enabled'] && $c['has_keys'] && $c['has_passkey'] && $c['shortcode'] !== '';
    }

    /** 0712 345 678, +254712345678 and 254712345678 all become 254712345678; anything else is null. */
    public static function msisdn(string $raw): ?string
    {
        $d = preg_replace('/\D+/', '', $raw);
        if (preg_match('/^0([17]\d{8})$/', $d, $m)) {
            return '254'.$m[1];
        }

        return preg_match('/^254[17]\d{8}$/', $d) ? $d : null;
    }

    private function bearer(array $s, string $base): string
    {
        $tok = Http::timeout(15)->withBasicAuth(Crypt::decryptString($s['consumer_key']), Crypt::decryptString($s['consumer_secret']))->get($base.'/oauth/v1/generate', ['grant_type' => 'client_credentials']);
        if (! $tok->successful() || ! $tok->json('access_token')) {
            throw new ApiError('Safaricom rejected the consumer key and secret.', 'SAFARICOM', 502);
        }

        return (string) $tok->json('access_token');
    }

    /**
     * Ask the guest's phone to pay. The result arrives at the STK address and is recorded by recordStk(); the caller keeps the CheckoutRequestID to match it.
     *
     * @return array{checkout_request_id: string, message: string}
     */
    public function stkPush(string $phone, int $amountCents, string $ref, string $description): array
    {
        if (! $this->stkReady()) {
            throw new ApiError('M-Pesa payment is not switched on. Save the shortcode, keys and passkey in the Back Office.', 'NOT_ENABLED', 409);
        }
        $msisdn = self::msisdn($phone) ?? throw new ApiError('Enter a Safaricom number such as 0712 345 678.', 'BAD_PHONE', 422);
        if ($amountCents < 100) {
            throw new ApiError('The amount is too small for an M-Pesa payment.', 'BAD_AMOUNT', 422);
        }
        $s = $this->raw();
        $cfg = $this->settings();
        $base = $cfg['environment'] === 'live' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
        $stamp = now('Africa/Nairobi')->format('YmdHis');
        try {
            $r = Http::timeout(25)->withToken($this->bearer($s, $base))->post($base.'/mpesa/stkpush/v1/processrequest', [
                'BusinessShortCode' => $cfg['shortcode'], 'Password' => base64_encode($cfg['shortcode'].Crypt::decryptString($s['passkey']).$stamp), 'Timestamp' => $stamp,
                'TransactionType' => $cfg['qr_type'] === 'PB' ? 'CustomerPayBillOnline' : 'CustomerBuyGoodsOnline', 'Amount' => (int) ceil($amountCents / 100), 'PartyA' => $msisdn, 'PartyB' => $cfg['shortcode'],
                'PhoneNumber' => $msisdn, 'CallBackURL' => $this->urls()['stk'], 'AccountReference' => mb_substr(self::normRef($ref), 0, 12) ?: 'TICKETS', 'TransactionDesc' => mb_substr($description, 0, 40) ?: 'Payment',
            ]);
        } catch (ApiError $e) {
            throw $e;
        } catch (Throwable) {
            throw new ApiError('Could not reach Safaricom just now. Try again.', 'SAFARICOM', 502);
        }
        $crid = (string) $r->json('CheckoutRequestID');
        if (! $r->successful() || (string) $r->json('ResponseCode') !== '0' || $crid === '') {
            throw new ApiError((string) ($r->json('errorMessage') ?: $r->json('ResponseDescription') ?: 'Safaricom did not send the request to the phone.'), 'SAFARICOM', 502);
        }

        return ['checkout_request_id' => $crid, 'message' => (string) ($r->json('CustomerMessage') ?: 'Check your phone and enter your M-Pesa PIN.')];
    }

    /**
     * Ask Safaricom how an STK push ended, for when the callback never arrived. Returns null while it is still pending or when Safaricom cannot say.
     *
     * @return array{ok: bool, message: string}|null
     */
    public function stkQuery(string $checkoutRequestId): ?array
    {
        if (! $this->stkReady()) {
            return null;
        }
        $s = $this->raw();
        $cfg = $this->settings();
        $base = $cfg['environment'] === 'live' ? 'https://api.safaricom.co.ke' : 'https://sandbox.safaricom.co.ke';
        $stamp = now('Africa/Nairobi')->format('YmdHis');
        try {
            $r = Http::timeout(20)->withToken($this->bearer($s, $base))->post($base.'/mpesa/stkpushquery/v1/query', ['BusinessShortCode' => $cfg['shortcode'],
                'Password' => base64_encode($cfg['shortcode'].Crypt::decryptString($s['passkey']).$stamp), 'Timestamp' => $stamp, 'CheckoutRequestID' => $checkoutRequestId]);
        } catch (Throwable) {
            return null;
        }
        $code = $r->json('ResultCode');
        if ($code === null || $code === '') {
            return null;   // "request is being processed" comes back as an error body without a ResultCode
        }

        return ['ok' => (string) $code === '0', 'message' => (string) ($r->json('ResultDesc') ?: 'Not paid')];
    }

    private function registered(array $s, bool $ok, string $msg): array
    {
        $s['registered_at'] = $ok ? now()->toIso8601String() : null;
        $s['registered_note'] = $msg;
        Setting::put(self::KEY, $s);
        Audit::record('mpesa.register_urls', 'mpesa', null, null, ['ok' => $ok, 'message' => $msg]);

        return ['ok' => $ok, 'message' => $msg];
    }
}
