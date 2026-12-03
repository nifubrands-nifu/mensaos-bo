<?php

namespace App\Services;

use App\Mail\ReservationMail;
use App\Models\GuestMessage;
use App\Models\Integration;
use App\Models\Reservation;
use App\Models\Site;
use App\Services\Ops\IntegrationService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Mail;

/**
 * Confirmations, reminders and deposit notices to guests by email, SMS and WhatsApp. Messages are written to a queue first (never sent inside the
 * guest's request), sent by the scheduler, retried with a delay when email fails, and never sent twice: a message has a unique key, and an SMS or
 * WhatsApp call whose outcome is unknown (the provider may have sent it) is left for a person to resend.
 * SMS and WhatsApp go through Integrations ("sms", "whatsapp"); email uses the mail settings of the installation.
 */
class GuestMessageService
{
    public const CHANNELS = ['email' => 'Email', 'sms' => 'SMS', 'whatsapp' => 'WhatsApp'];

    public const KINDS = ['confirmation' => 'Booking confirmed', 'requested' => 'Request received', 'cancelled' => 'Cancelled', 'deposit_due' => 'Deposit requested', 'deposit_received' => 'Deposit received', 'reminder' => 'Reminder'];

    public const SUBJECTS = ['confirmation' => 'Your table at {site} is confirmed', 'requested' => 'We received your request at {site}', 'cancelled' => 'Your reservation at {site} is cancelled',
        'deposit_due' => 'Deposit needed to keep your table at {site}', 'deposit_received' => 'Deposit received for your table at {site}', 'reminder' => 'Reminder: your table at {site}'];

    public const TEMPLATES = [
        'confirmation' => 'Hi {name}, your table at {site} is confirmed: {party} on {date} at {time}{area}. Ref {number}.{deposit_line} Manage or cancel: {link}',
        'requested' => 'Hi {name}, we received your request for {party} on {date} at {time} at {site}. We will confirm shortly. Ref {number}. {link}',
        'cancelled' => 'Hi {name}, your reservation {number} at {site} on {date} at {time} is cancelled.{deposit_outcome}',
        'deposit_due' => 'Hi {name}, to keep your table at {site} on {date} at {time} please pay a deposit of {deposit} by {deposit_due}. {instructions} Ref {number}.',
        'deposit_received' => 'Thank you {name}. We received your deposit of {deposit} for {date} at {time} at {site}. Ref {number}.',
        'reminder' => 'Reminder: your table at {site} is on {date} at {time} for {party}. Ref {number}. If plans change, cancel here: {link}',
    ];

    public const PLACEHOLDERS = ['name', 'site', 'party', 'date', 'time', 'area', 'number', 'link', 'deposit', 'deposit_due', 'deposit_line', 'deposit_outcome', 'instructions'];

    private const BACKOFF = [1, 5, 15, 60, 180];

    // ------------------------------------------------------------------ building

    /** @return array<string, string> */
    public function variables(Reservation $r, Site $site): array
    {
        $s = OnlineBookingService::settings($site);
        $tz = $site->timezone ?: 'UTC';
        $local = $r->starts_at->copy()->setTimezone($tz);
        $money = fn (?int $c) => $site->currency.' '.number_format((int) $c / 100, 2);
        $due = $r->deposit_due_at?->copy()->setTimezone($tz);
        $line = '';
        if ($r->deposit_status === 'due') {
            $line = ' A deposit of '.$money($r->deposit_cents).' is needed'.($due ? ' by '.$due->format('D j M H:i') : '').'.'.($s['deposit_instructions'] ? ' '.$s['deposit_instructions'] : '');
        }
        $outcome = match ($r->deposit_status) {
            'refund_due' => ' Your deposit of '.$money($r->deposit_cents).' will be refunded.',
            'forfeited' => ' The deposit of '.$money($r->deposit_cents).' is not refundable under the booking terms.',
            default => '',
        };

        return ['name' => $r->guest_name, 'site' => $site->name, 'party' => $r->party_size.' '.($r->party_size === 1 ? 'guest' : 'guests'), 'date' => $local->format('D j M'), 'time' => $local->format('H:i'),
            'area' => $r->venue_id ? ' ('.(\App\Models\Venue::find($r->venue_id)?->name ?? '').')' : '', 'number' => $r->number, 'link' => $r->source === 'online' ? OnlineBookingService::manageUrl($site, $r) : '',
            'deposit' => $money($r->deposit_cents), 'deposit_due' => $due ? $due->format('D j M H:i') : '', 'deposit_line' => $line, 'deposit_outcome' => $outcome, 'instructions' => $s['deposit_instructions']];
    }

    public static function render(string $template, array $vars): string
    {
        $out = preg_replace_callback('/\{([a-z_]+)\}/', fn ($m) => array_key_exists($m[1], $vars) ? (string) $vars[$m[1]] : $m[0], $template);

        return trim(preg_replace('/[ \t]{2,}/', ' ', preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $out)));
    }

    /** E.164 for a phone typed by a guest, or null. */
    public static function phone(string $raw, string $countryCode = '+254'): ?string
    {
        $raw = trim($raw);
        $plus = str_starts_with($raw, '+');
        $d = preg_replace('/\D/', '', $raw);
        $cc = preg_replace('/\D/', '', $countryCode);
        if ($d === '') {
            return null;
        }
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        } elseif (! $plus) {
            $d = str_starts_with($d, '0') ? $cc.substr($d, 1) : (strlen($d) <= 9 ? $cc.$d : $d);
        }

        return strlen($d) >= 9 && strlen($d) <= 15 ? '+'.$d : null;
    }

    // ------------------------------------------------------------------ queueing

    /**
     * Queues one message per chosen channel. Safe to call twice for the same event: the unique key stops a duplicate.
     *
     * @param  list<string>|null  $channels  null = the channels the guest chose
     * @return int messages queued
     */
    public function queue(Reservation $r, string $kind, ?array $channels = null, string $suffix = ''): int
    {
        $site = Site::findOrFail($r->site_id);
        $s = OnlineBookingService::settings($site);
        $want = $channels ?? ($r->notify ?: []);
        $tpl = ($s['templates'][$kind] ?? '') !== '' ? $s['templates'][$kind] : self::TEMPLATES[$kind === 'manual' ? 'confirmation' : $kind];
        $vars = $this->variables($r, $site);
        $n = 0;
        foreach (array_unique($want) as $ch) {
            if (! isset(self::CHANNELS[$ch]) || empty($s['channels'][$ch])) {
                continue;
            }
            $to = $ch === 'email' ? trim((string) $r->email) : self::phone((string) $r->phone, $s['country_code']);
            if (! $to || ($ch === 'email' && ! filter_var($to, FILTER_VALIDATE_EMAIL))) {
                continue;
            }
            $body = self::render($tpl, $vars);
            if ($body === '') {
                continue;
            }
            $subject = $ch === 'email' ? mb_substr(self::render(self::SUBJECTS[$kind] ?? 'Your reservation at {site}', $vars), 0, 160) : null;
            try {
                GuestMessage::create(['site_id' => $site->id, 'reservation_id' => $r->id, 'channel' => $ch, 'kind' => $kind, 'to' => $to, 'subject' => $subject, 'body' => $body, 'status' => 'queued',
                    'dedupe_key' => mb_substr($kind.':'.$r->id.':'.$ch.($suffix !== '' ? ':'.$suffix : ''), 0, 80)]);
                $n++;
            } catch (QueryException) {
                // already queued for this event
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------ sending

    /** @return array{sent: int, failed: int, waiting: int} */
    public function process(int $limit = 50): array
    {
        $out = ['sent' => 0, 'failed' => 0, 'waiting' => 0];
        $rows = GuestMessage::where('status', 'queued')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit($limit)->get();
        foreach ($rows as $m) {
            $this->deliver($m);
            $m->refresh()->status === 'sent' ? $out['sent']++ : ($m->status === 'queued' ? $out['waiting']++ : $out['failed']++);
        }

        return $out;
    }

    /** Sends one message now. A person pressing "resend" on a failed or unknown message goes through here too. */
    public function deliver(GuestMessage $m, bool $resend = false): GuestMessage
    {
        if ($resend) {
            if (! in_array($m->status, ['failed', 'unknown'], true)) {
                throw new \App\Support\ApiError('Only a failed message, or one whose result is unknown, can be sent again.', 'BAD_STATE', 409);
            }
            $m->update(['status' => 'queued', 'attempts' => 0, 'next_attempt_at' => null, 'last_error' => null, 'dedupe_key' => $m->dedupe_key ? mb_substr($m->dedupe_key, 0, 60).':r'.($m->id).now()->format('His') : null]);
        }
        $m = GuestMessage::lockForUpdate()->find($m->id) ?? $m;
        if ($m->status !== 'queued') {
            return $m;
        }
        $site = Site::find($m->site_id);
        try {
            if ($m->channel === 'email') {
                Mail::to($m->to)->send(new ReservationMail((string) $m->subject, $m->body, $site?->name ?? ''));
                $m->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $m->attempts + 1, 'last_error' => null]);
            } else {
                $this->viaIntegration($m, $site);
            }
        } catch (\Throwable $e) {
            $attempts = $m->attempts + 1;
            $more = $attempts < count(self::BACKOFF) + 1;
            $m->update(['attempts' => $attempts, 'status' => $more ? 'queued' : 'failed', 'next_attempt_at' => $more ? now()->addMinutes(self::BACKOFF[$attempts - 1] ?? 180) : null,
                'last_error' => mb_substr(Ops\Redactor::text($e->getMessage()), 0, 255)]);
            report($e);
        }

        return $m->refresh();
    }

    private function viaIntegration(GuestMessage $m, ?Site $site): void
    {
        $i = Integration::where('adapter', $m->channel)->where('status', 'enabled')->orderBy('id')->first();
        if (! $i) {
            // not lost: it is tried again later (with the usual back-off), so it goes out once the service is switched on
            throw new \RuntimeException('No '.self::CHANNELS[$m->channel].' service is switched on (Integrations).');
        }
        $s = $site ? OnlineBookingService::settings($site) : OnlineBookingService::DEFAULTS;
        $vars = $m->reservation_id && ($r = Reservation::find($m->reservation_id)) && $site ? $this->variables($r, $site) : [];
        $tplName = $m->channel === 'whatsapp' ? ($s['whatsapp_templates'][$m->kind] ?? null) : null;
        $ev = app(IntegrationService::class)->callSystem($i, 'send', ['channel' => $m->channel, 'to' => $m->to, 'message' => $m->body, 'sender' => (string) ($i->settings['sender'] ?? ''),
            'reference' => $vars['number'] ?? null, 'template' => $tplName ?: null, 'params' => $tplName ? array_values(array_intersect_key($vars, array_flip(['name', 'site', 'party', 'date', 'time', 'number', 'link']))) : null],
            'gm-'.$m->id.'-'.substr(md5((string) $m->dedupe_key), 0, 12));
        match ($ev->status) {
            'ok' => $m->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $m->attempts + 1, 'provider_ref' => $ev->external_ref, 'last_error' => null]),
            'unknown' => $m->update(['status' => 'unknown', 'attempts' => $m->attempts + 1, 'last_error' => 'The service may or may not have sent it. Check with the provider before sending again.']),
            default => $m->update(['status' => 'failed', 'attempts' => $m->attempts + 1, 'last_error' => mb_substr((string) ($ev->message ?: 'The service refused the message.'), 0, 255)]),
        };
    }

    // ------------------------------------------------------------------ reminders

    /** Queues a reminder for confirmed online bookings starting within the site's reminder window. @return int queued */
    public function queueReminders(): int
    {
        $n = 0;
        foreach (Site::where('is_active', true)->get() as $site) {
            $s = OnlineBookingService::settings($site);
            if (! $s['enabled'] || (int) $s['reminder_hours'] <= 0) {
                continue;
            }
            $rows = Reservation::where('site_id', $site->id)->where('status', 'confirmed')->whereNotNull('notify')
                ->where('starts_at', '>', now())->where('starts_at', '<=', now()->addHours((int) $s['reminder_hours']))->get();
            foreach ($rows as $r) {
                if ($r->deposit_status === 'due') {
                    continue;                                                   // an unpaid hold gets the deposit notice, not a reminder
                }
                $n += $this->queue($r, 'reminder');
            }
        }

        return $n;
    }
}
