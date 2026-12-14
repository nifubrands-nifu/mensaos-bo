<?php

namespace App\Services;

use App\Models\CashMovement;
use App\Models\HouseEntry;
use App\Models\PosEvent;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\Site;
use App\Support\ApiError;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Takes the POS's journal. Every event has the POS's own stable id, so a retry is recognised and ignored (idempotent), and the
 * projections (sales, payments, shifts, cash movements) are rebuilt by upserting on the POS's ids, never by adding up blindly.
 * Contract: docs/SYNC_CONTRACT.md.
 */
class Ingestor
{
    /** type => required payload keys */
    public const TYPES = [
        'order.closed' => ['order_id', 'closed_at', 'total_cents'],
        'order.voided' => ['order_id', 'voided_at'],
        'device.upserted' => ['code', 'name', 'type'],
        'device.removed' => ['code'],
        'device.status' => ['code', 'status'],
        'route.saved' => ['target'],
        'wallet.debit' => ['edge_id', 'order_id', 'ref', 'program', 'amount_cents'],
        'payment.succeeded' => ['payment_id', 'order_id', 'amount_cents'],
        'refund.issued' => ['refund_id', 'payment_id', 'amount_cents'],
        'shift.opened' => ['shift_id', 'opened_at'],
        'shift.closed' => ['shift_id', 'closed_at'],
        'shift.transfer_difference' => ['shift_id', 'transfer_id'],
        'z_report.closed' => ['shift_id', 'report'],
        'cash.movement' => ['movement_id', 'type', 'amount_cents'],
        'house.charge' => ['entry_id', 'amount_cents'],
        'void.recorded' => ['ref', 'scope', 'item', 'voided_at'],
        'house.repayment' => ['entry_id', 'amount_cents'],
        'attendance.clock_in' => ['session_id', 'employee_code'],
        'attendance.clock_out' => ['session_id', 'employee_code'],
        'reservation.synced' => ['ref', 'status', 'starts_at'],
        'tip.recorded' => ['tip_id', 'kind', 'amount_cents'],
        'tip.cancelled' => ['tip_id', 'voided_at'],
        'writeoff.recorded' => ['line_id', 'item', 'value_cents'],
        'kitchen.prepared' => ['line_id', 'chef', 'ready_at'],
        'fiscal.receipt' => ['receipt_id', 'status'],
        'ops.sensitive' => ['audit_id', 'kind', 'severity'],
    ];

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{accepted: list<string>, duplicates: list<string>, rejected: list<array{event_id: string, error: string}>}
     */
    public function ingest(Site $site, string $terminal, array $events): array
    {
        $max = (int) config('backoffice.sync.max_batch', 500);
        if (count($events) > $max) {
            throw new ApiError("Send at most $max events at a time.", 'BATCH_TOO_LARGE', 413);
        }
        $out = ['accepted' => [], 'duplicates' => [], 'rejected' => []];
        foreach ($events as $ev) {
            if (! is_array($ev) || ! is_scalar($ev['event_id'] ?? '') || ! is_scalar($ev['type'] ?? '')) {
                $out['rejected'][] = ['event_id' => '', 'error' => 'An event must be an object with a text event_id and type.'];
                continue;
            }
            $id = (string) ($ev['event_id'] ?? '');
            $type = str_replace("\0", '', (string) ($ev['type'] ?? ''));
            $payload = $ev['payload'] ?? null;
            if ($id === '' || mb_strlen($id) > 80 || ! is_array($payload)) {
                $out['rejected'][] = ['event_id' => $id, 'error' => 'An event needs an event_id and a payload.'];
                continue;
            }
            if (PosEvent::where('site_id', $site->id)->where('event_id', $id)->exists()) {
                $out['duplicates'][] = $id;
                continue;
            }
            try {
                $at = Carbon::parse((string) ($ev['occurred_at'] ?? now()));
            } catch (\Throwable) {
                $out['rejected'][] = ['event_id' => $id, 'error' => 'occurred_at is not a valid time.'];
                continue;
            }
            if (! isset(self::TYPES[$type])) {
                // Not an error: a newer POS may send types this back office does not know yet. Keep it, do not project it.
                $this->store($site, $id, $type, $terminal, $at, $payload, 'ignored', 'Unknown event type.');
                $out['accepted'][] = $id;
                continue;
            }
            if ($missing = array_filter(self::TYPES[$type], fn ($k) => ! array_key_exists($k, $payload))) {
                $out['rejected'][] = ['event_id' => $id, 'error' => 'Missing: '.implode(', ', $missing).'.'];
                continue;
            }
            try {
                DB::transaction(function () use ($site, $id, $type, $terminal, $at, $payload) {
                    $this->store($site, $id, $type, $terminal, $at, $payload, 'processed', null);
                    $this->project($site, $terminal, $type, $payload, $at);
                });
                $out['accepted'][] = $id;
            } catch (QueryException $e) {
                if (PosEvent::where('site_id', $site->id)->where('event_id', $id)->exists()) {   // two requests raced with the same event
                    $out['duplicates'][] = $id;
                } else {
                    throw $e;
                }
            } catch (\Throwable $e) {
                // Bad data inside a known event type (an unparseable date, say). One bad event must not fail the batch or hide the rest:
                // keep it as 'failed' so it shows in the data checks, and tell the terminal.
                report($e);
                try {
                    $this->store($site, $id, $type, $terminal, $at, $payload, 'failed', mb_substr($e->getMessage(), 0, 250));
                } catch (\Throwable) {
                }
                $out['rejected'][] = ['event_id' => $id, 'error' => 'The event could not be applied: '.mb_substr($e->getMessage(), 0, 120)];
            }
        }

        return $out;
    }

    private function store(Site $site, string $id, string $type, string $terminal, Carbon $at, array $payload, string $status, ?string $error): void
    {
        PosEvent::create(['site_id' => $site->id, 'event_id' => $id, 'type' => mb_substr($type, 0, 40), 'terminal_code' => $terminal, 'occurred_at' => $at, 'payload' => $payload, 'status' => $status, 'error' => $error]);
    }

    private function project(Site $site, string $terminal, string $type, array $p, Carbon $at): void
    {
        $tz = $site->timezone ?: 'UTC';
        switch ($type) {
            case 'order.closed':
                if (! is_numeric($p['order_id']) || (int) $p['order_id'] < 1 || ! is_numeric($p['total_cents'])) {
                    throw new \InvalidArgumentException('order_id and total_cents must be numbers.');
                }
                $closed = Carbon::parse($p['closed_at']);
                $sale = Sale::firstOrNew(['site_id' => $site->id, 'pos_order_id' => (int) $p['order_id']]);
                $sale->fill([
                    'order_type' => $p['order_type'] ?? null, 'status' => $sale->status === 'voided' ? 'voided' : 'closed', 'waiter' => $p['waiter'] ?? null, 'table_label' => $p['table'] ?? null,
                    'terminal_code' => $terminal ?: null, 'pos_shift_id' => ShiftReprocessService::shiftFor($site->id, (int) $p['order_id'], $p['shift_id'] ?? null), 'guests' => $p['guests'] ?? null,
                    'opened_at' => isset($p['opened_at']) ? Carbon::parse($p['opened_at']) : null, 'closed_at' => $closed, 'business_date' => $closed->copy()->setTimezone($tz)->toDateString(),
                    'currency' => $p['currency'] ?? $site->currency, 'subtotal_cents' => (int) ($p['subtotal_cents'] ?? $p['total_cents']), 'discount_cents' => (int) ($p['discount_cents'] ?? 0),
                    'fee_cents' => (int) ($p['fee_cents'] ?? 0), 'tax_cents' => (int) ($p['tax_cents'] ?? 0), 'total_cents' => (int) $p['total_cents'],
                    'config_version' => $p['config_version'] ?? null, 'lines' => $p['lines'] ?? null,
                ])->save();
                try {
                    app(FxService::class)->snapshot($sale, $p['fx'] ?? null);
                } catch (\Throwable $e) {
                    report($e);   // a conversion problem must never lose the sale; it stays unconverted and shows in the missing list
                }
                $this->lines($sale, $p['lines'] ?? []);
                $this->taxes($sale, (array) ($p['tax_lines'] ?? []));
                if (! empty($p['customer'])) {
                    $this->linkCustomer($sale, (string) $p['customer']);
                }
                if (! empty($p['loyalty']['applied']) && $sale->customer_id) {
                    try {   // campaigns the till quoted: committed once per order; a failure must never lose the sale
                        $gave = array_sum(array_map(fn ($a) => (int) ($a['discount_cents'] ?? 0), $p['loyalty']['applied']));
                        app(LoyaltyCampaigns::class)->commit($site, (int) $p['order_id'], \App\Models\Customer::findOrFail($sale->customer_id), $p['loyalty']['applied'],
                            ['order_type' => $p['order_type'] ?? null, 'total_cents' => (int) $p['total_cents'] + $gave, 'lines' => $p['lines'] ?? []]);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
                if (! empty($p['loyalty']['combos'])) {
                    try {
                        app(ComboEngine::class)->commit($site, (int) $p['order_id'], $p['loyalty']['combos']);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
                try {
                    app(EReceipts::class)->forClosedOrder($sale->refresh(), $site, $p);
                    $sale->customer_id && app(LoyaltyEvents::class)->emit('order.paid', ['customer_id' => $sale->customer_id, 'order_ref' => (int) $p['order_id'], 'total_cents' => (int) $p['total_cents'], 'site_id' => $site->id], 'paid:'.$site->id.':'.$p['order_id']);
                } catch (\Throwable $e) {
                    report($e);
                }
                if (! empty($p['event'])) {
                    $this->linkEvent($sale, (string) $p['event']);
                }
                $this->recompute($site->id, (int) $p['order_id']);
                $this->deplete($sale);
                break;
            case 'wallet.debit':   // an offline spend from a till: always booked, never dropped
                $guest = \App\Models\Customer::where('number', (string) $p['ref'])->first();
                $acct = $guest ? DB::table('wallet_accounts')->join('wallet_programs', 'wallet_programs.id', '=', 'wallet_accounts.program_id')->where('wallet_programs.code', (string) $p['program'])->where('wallet_accounts.customer_id', $guest->id)->first(['wallet_accounts.*']) : null;
                if ($guest && $acct) {
                    $r = app(WalletService::class)->pay($site, (string) $p['program'], $guest, (int) $p['amount_cents'], (string) $p['order_id'], (string) $p['edge_id'], [], true);
                    $prog = DB::table('wallet_programs')->find($acct->program_id);
                    if (! $r['repeated'] && isset($p['offline_since']) && $prog && Carbon::parse($p['offline_since'])->lt(now()->subHours((int) $prog->offline_grace_hours))) {
                        app(WalletService::class)->flagGrace($prog, $acct->id, 'Spent after the till had been offline longer than '.$prog->offline_grace_hours.' hours.');
                    }
                    if (! $r['repeated'] && $prog && $prog->offline_mode === 'none') {
                        app(WalletService::class)->flagGrace($prog, $acct->id, 'An offline payment was made on a program that does not allow offline spending.');
                    }
                } else {
                    report(new \RuntimeException('Offline wallet payment for an unknown guest or wallet: '.json_encode(['ref' => $p['ref'], 'program' => $p['program'], 'order' => $p['order_id']])));
                }
                break;
            case 'order.voided':
                $when = Carbon::parse($p['voided_at']);
                $sale = Sale::firstOrNew(['site_id' => $site->id, 'pos_order_id' => (int) $p['order_id']]);
                $sale->fill(['status' => 'voided', 'void_reason' => isset($p['reason']) ? mb_substr((string) $p['reason'], 0, 120) : null, 'closed_at' => $sale->closed_at ?? $when,
                    'business_date' => $sale->business_date ?? $when->copy()->setTimezone($tz)->toDateString(), 'waiter' => $sale->waiter ?? ($p['waiter'] ?? null)])->save();
                $this->deplete($sale);
                try {
                    app(LoyaltyCampaigns::class)->reverseOrder($site, (int) $p['order_id']);
                    app(ComboEngine::class)->reverseOrder($site, (int) $p['order_id']);
                    app(WalletService::class)->reverseOrder($site, (string) $p['order_id']);
                    $sale->customer_id && app(LoyaltyEvents::class)->emit('order.refunded', ['customer_id' => $sale->customer_id, 'order_ref' => (int) $p['order_id'], 'site_id' => $site->id], 'void:'.$site->id.':'.$p['order_id']);
                } catch (\Throwable $e) {
                    report($e);
                }
                break;
            case 'payment.succeeded':
                SalePayment::updateOrCreate(['site_id' => $site->id, 'pos_payment_id' => (int) $p['payment_id']], [
                    'pos_order_id' => (int) $p['order_id'], 'method' => $p['method'] ?? null, 'tender_label' => $p['tender_label'] ?? null, 'amount_cents' => (int) $p['amount_cents'],
                    'pos_shift_id' => ShiftReprocessService::shiftFor($site->id, (int) $p['order_id'], $p['shift_id'] ?? null), 'paid_at' => isset($p['paid_at']) ? Carbon::parse($p['paid_at']) : $at,
                    'reference' => isset($p['reference']) && $p['reference'] !== '' ? mb_substr((string) $p['reference'], 0, 80) : null,
                ]);
                $this->recomputeRefunds($site->id, (int) $p['payment_id']);        // picks up a refund that came first
                $this->recompute($site->id, (int) $p['order_id']);
                break;
            case 'refund.issued':
                // Refunds are kept as rows and the payment's refunded amount is their sum, so a refund that arrives before its
                // payment (offline, out of order) is not lost and a repeated event cannot count twice.
                $pay = SalePayment::where('site_id', $site->id)->where('pos_payment_id', (int) $p['payment_id'])->first();
                \App\Models\SaleRefund::updateOrCreate(['site_id' => $site->id, 'pos_refund_id' => (int) $p['refund_id']], [
                    'pos_payment_id' => (int) $p['payment_id'], 'pos_order_id' => isset($p['order_id']) ? (int) $p['order_id'] : ($pay->pos_order_id ?? null), 'amount_cents' => (int) $p['amount_cents'], 'refunded_at' => $at,
                ]);
                $this->recomputeRefunds($site->id, (int) $p['payment_id']);
                break;
            case 'z_report.closed':
                $z = (array) $p['report'];
                $closedAt = isset($z['closed_at']) ? Carbon::parse($z['closed_at']) : $at;
                $cash = (array) ($z['cash'] ?? []);
                DB::table('pos_z_reports')->updateOrInsert(['site_id' => $site->id, 'pos_shift_id' => (int) $p['shift_id'], 'mode' => mb_substr((string) ($z['mode'] ?? 'single'), 0, 10)], [
                    'register' => isset($z['register']) ? mb_substr((string) $z['register'], 0, 80) : null, 'terminal' => isset($z['terminal']) ? mb_substr((string) $z['terminal'], 0, 40) : null,
                    'cashier' => $z['cashier'] ?? null, 'opened_by' => $z['opened_by'] ?? null, 'closed_by' => $z['closed_by'] ?? null,
                    'opened_at' => isset($z['opened_at']) ? Carbon::parse($z['opened_at']) : null, 'closed_at' => $closedAt, 'business_date' => $closedAt->copy()->setTimezone($tz)->toDateString(), 'currency' => $z['currency'] ?? $site->currency,
                    'orders' => (int) ($z['orders'] ?? 0), 'sales_cents' => (int) (((array) ($z['sales'] ?? []))['total'] ?? 0),
                    'cash_expected_cents' => isset($cash['expected']) ? (int) $cash['expected'] : null, 'cash_counted_cents' => isset($cash['counted']) ? (int) $cash['counted'] : null, 'cash_variance_cents' => isset($cash['variance']) ? (int) $cash['variance'] : null,
                    'report' => json_encode($z), 'created_at' => now(), 'updated_at' => now(),
                ]);
                break;
            case 'shift.transfer_difference':
                // The main till counted a different amount than this till handed over. Counted once (the event id is unique), and added to the till's
                // shortage or surplus so a Back Office decision on the shortage covers it too.
                $s = Shift::where('site_id', $site->id)->where('pos_shift_id', (int) $p['shift_id'])->first();
                if ($s) {
                    $s->update(['shortage_cents' => (int) $s->shortage_cents + max(0, (int) ($p['shortage_cents'] ?? 0)), 'surplus_cents' => (int) $s->surplus_cents + max(0, (int) ($p['surplus_cents'] ?? 0)),
                        'transfer_difference_cents' => (int) ($p['received_cents'] ?? 0) - (int) ($p['declared_cents'] ?? 0)]);
                }
                break;
            case 'shift.opened':
            case 'shift.closed':
                $s = Shift::firstOrNew(['site_id' => $site->id, 'pos_shift_id' => (int) $p['shift_id']]);
                $closing = $type === 'shift.closed';
                $s->fill(array_filter([
                    'cashier' => $p['cashier'] ?? null, 'cashier_code' => isset($p['cashier_code']) ? mb_substr((string) $p['cashier_code'], 0, 40) : null, 'opened_at' => isset($p['opened_at']) ? Carbon::parse($p['opened_at']) : null, 'opening_cents' => isset($p['opening_cents']) ? (int) $p['opening_cents'] : null,
                    'open_note' => $p['open_note'] ?? null,
                ], fn ($v) => $v !== null));
                if ($closing) {
                    $s->fill(['status' => 'closed', 'closed_at' => Carbon::parse($p['closed_at']), 'expected_cents' => $p['expected_cents'] ?? null, 'counted_cents' => $p['counted_cents'] ?? null,
                        'variance_cents' => $p['variance_cents'] ?? null, 'close_note' => $p['note'] ?? null]);
                    if (array_key_exists('count_result', $p)) {   // newer tills send the count entries and the verdict
                        $s->fill(['count_result' => in_array($p['count_result'], ['exact', 'short', 'over'], true) ? $p['count_result'] : null, 'count_attempts' => (int) ($p['count_attempts'] ?? 0),
                            'counts' => collect((array) ($p['counts'] ?? []))->map(fn ($c) => ['attempt' => (int) ($c['attempt'] ?? 0), 'amount_cents' => (int) ($c['amount_cents'] ?? 0), 'at' => $c['at'] ?? null])->values()->all(),
                            'shortage_cents' => max(0, (int) ($p['shortage_cents'] ?? 0)), 'surplus_cents' => max(0, (int) ($p['surplus_cents'] ?? 0))]);
                    }
                } elseif (! $s->exists) {
                    $s->status = 'open';
                }
                $s->save();
                break;
            case 'house.charge':
            case 'house.repayment':
                HouseEntry::updateOrCreate(['site_id' => $site->id, 'pos_entry_id' => (int) $p['entry_id']], [
                    'type' => $type === 'house.charge' ? 'charge' : 'repayment', 'account_code' => $p['account_code'] ?? null, 'account_name' => isset($p['account_name']) ? mb_substr((string) $p['account_name'], 0, 100) : null,
                    'kind' => $p['kind'] ?? null, 'employee' => $p['employee'] ?? null, 'amount_cents' => (int) $p['amount_cents'], 'pos_order_id' => $p['order_id'] ?? null,
                    'method' => $p['method'] ?? null, 'note' => isset($p['note']) ? mb_substr((string) $p['note'], 0, 250) : null, 'pos_shift_id' => $p['shift_id'] ?? null,
                    'occurred_at' => isset($p['at']) ? Carbon::parse($p['at']) : $at,
                ]);
                break;
            case 'attendance.clock_in':
            case 'attendance.clock_out':
                if (! app(TimekeepingService::class)->fromPos($site, $type, $p, isset($p['at']) ? Carbon::parse($p['at']) : $at)) {
                    PosEvent::whereKey(PosEvent::where('site_id', $site->id)->where('type', $type)->max('id'))->update(['status' => 'ignored', 'error' => 'No employee carries that code.']);
                }
                break;
            case 'reservation.synced':
                if (app(PosReservations::class)->apply($site, $p, $at) === 'unknown') {
                    PosEvent::whereKey(PosEvent::where('site_id', $site->id)->where('type', $type)->max('id'))->update(['status' => 'ignored', 'error' => 'Reservation not known here.']);
                }
                break;
            case 'tip.recorded':
                DB::table('tips')->updateOrInsert(['site_id' => $site->id, 'pos_tip_id' => (int) $p['tip_id']], [
                    'pos_order_id' => $p['order_id'] ?? null, 'kind' => in_array($p['kind'], ['tip', 'charity'], true) ? $p['kind'] : 'tip', 'method' => $p['method'] ?? null, 'tender_label' => $p['tender_label'] ?? null,
                    'amount_cents' => (int) $p['amount_cents'], 'currency' => $p['currency'] ?? $site->currency, 'pos_shift_id' => $p['shift_id'] ?? null, 'waiter' => $p['waiter'] ?? null, 'recorded_by' => $p['recorded_by'] ?? null,
                    'occurred_at' => isset($p['at']) ? Carbon::parse($p['at']) : $at,
                ]);
                break;
            case 'tip.cancelled':   // may arrive before the tip itself; the later "recorded" keeps the cancellation
                DB::table('tips')->updateOrInsert(['site_id' => $site->id, 'pos_tip_id' => (int) $p['tip_id']], ['voided_at' => Carbon::parse($p['voided_at']), 'void_reason' => isset($p['reason']) ? mb_substr((string) $p['reason'], 0, 200) : null]);
                break;
            case 'writeoff.recorded':
                $when = isset($p['at']) ? Carbon::parse($p['at']) : $at;
                $ref = ($p['source'] ?? 'deleted') === 'complimentary' ? 'free:'.($p['order_id'] ?? 0).':'.$p['line_id'] : 'line:'.$p['line_id'];
                DB::table('pos_write_offs')->updateOrInsert(['site_id' => $site->id, 'pos_ref' => $ref], [
                    'pos_order_id' => $p['order_id'] ?? null, 'source' => ($p['source'] ?? 'deleted') === 'complimentary' ? 'complimentary' : 'deleted', 'item' => mb_substr((string) $p['item'], 0, 160), 'sku' => $p['sku'] ?? null, 'category' => isset($p['category']) ? mb_substr((string) $p['category'], 0, 80) : null,
                    'qty' => (float) ($p['qty'] ?? 1), 'value_cents' => (int) $p['value_cents'], 'reason' => isset($p['reason']) ? mb_substr((string) $p['reason'], 0, 120) : null, 'comment' => isset($p['comment']) ? mb_substr((string) $p['comment'], 0, 255) : null,
                    'bearer_type' => in_array($p['bearer_type'] ?? 'house', ['house', 'waiter', 'employee'], true) ? $p['bearer_type'] : 'house', 'bearer' => $p['bearer'] ?? null, 'by' => $p['by'] ?? null, 'order_type' => $p['order_type'] ?? null,
                    'currency' => $p['currency'] ?? $site->currency, 'business_date' => $when->copy()->setTimezone($tz)->toDateString(), 'occurred_at' => $when,
                ]);
                break;
            case 'void.recorded':
                $vat = isset($p['voided_at']) ? Carbon::parse($p['voided_at']) : $at;
                DB::table('pos_voids')->updateOrInsert(['site_id' => $site->id, 'pos_ref' => mb_substr((string) $p['ref'], 0, 60)], [
                    'scope' => ($p['scope'] ?? 'item') === 'order' ? 'order' : 'item', 'pos_order_id' => $p['order_id'] ?? null, 'order_type' => $p['order_type'] ?? null, 'table_label' => isset($p['table']) ? mb_substr((string) $p['table'], 0, 40) : null,
                    'item' => mb_substr((string) $p['item'], 0, 160), 'sku' => $p['sku'] ?? null, 'qty' => (float) ($p['qty'] ?? 1), 'value_cents' => (int) ($p['value_cents'] ?? 0),
                    'reason_code' => $p['reason_code'] ?? null, 'reason' => isset($p['reason']) ? mb_substr((string) $p['reason'], 0, 160) : null, 'comment' => isset($p['comment']) ? mb_substr((string) $p['comment'], 0, 255) : null,
                    'voided_by' => $p['voided_by'] ?? null, 'authorized_by' => $p['authorized_by'] ?? null, 'posted_by' => $p['posted_by'] ?? null,
                    'stock_effect' => isset($p['stock_effect']) ? mb_substr((string) $p['stock_effect'], 0, 120) : null, 'writes_off' => (bool) ($p['writes_off'] ?? false),
                    'bearer_type' => in_array($p['bearer_type'] ?? 'house', ['house', 'waiter', 'employee'], true) ? $p['bearer_type'] : 'house', 'bearer' => $p['bearer'] ?? null,
                    'currency' => $p['currency'] ?? $site->currency, 'business_date' => $vat->copy()->setTimezone($tz)->toDateString(),
                    'posted_at' => isset($p['posted_at']) ? Carbon::parse($p['posted_at']) : null, 'voided_at' => $vat,
                ]);
                break;
            case 'kitchen.prepared':
                $ready = Carbon::parse($p['ready_at']);
                DB::table('chef_productions')->updateOrInsert(['site_id' => $site->id, 'pos_line_id' => (int) $p['line_id']], [
                    'pos_order_id' => $p['order_id'] ?? null, 'chef' => mb_substr((string) $p['chef'], 0, 100), 'chef_code' => $p['chef_code'] ?? null, 'item' => mb_substr((string) ($p['item'] ?? '?'), 0, 160), 'qty' => (float) ($p['qty'] ?? 1),
                    'cooking_at' => isset($p['cooking_at']) ? Carbon::parse($p['cooking_at']) : null, 'ready_at' => $ready, 'business_date' => $ready->copy()->setTimezone($tz)->toDateString(),
                ]);
                break;
            case 'fiscal.receipt':
                $row = DB::table('fiscal_receipts')->where('site_id', $site->id)->where('pos_receipt_id', (int) $p['receipt_id'])->first();
                $seen = isset($p['at']) ? Carbon::parse($p['at']) : $at;
                if ($row && $row->updated_pos_at && Carbon::parse($row->updated_pos_at)->gt($seen)) {
                    break;   // an older status arriving late must not undo a newer one
                }
                DB::table('fiscal_receipts')->updateOrInsert(['site_id' => $site->id, 'pos_receipt_id' => (int) $p['receipt_id']], [
                    'pos_order_id' => $p['order_id'] ?? null, 'plugin_id' => $p['plugin_id'] ?? null, 'status' => (string) $p['status'], 'attempts' => (int) ($p['attempts'] ?? 0), 'reference' => $p['reference'] ?? null,
                    'error' => isset($p['error']) ? mb_substr((string) $p['error'], 0, 255) : null, 'created_pos_at' => isset($p['created_at']) ? Carbon::parse($p['created_at']) : ($row->created_pos_at ?? $seen),
                    'submitted_at' => isset($p['submitted_at']) ? Carbon::parse($p['submitted_at']) : null, 'updated_pos_at' => $seen, 'business_date' => (isset($p['created_at']) ? Carbon::parse($p['created_at']) : $seen)->copy()->setTimezone($tz)->toDateString(),
                ]);
                break;
            case 'ops.sensitive':   // Smart Ops: a void, reprint, refund, discount or no-sale seen on the till
                $when = isset($p['at']) ? Carbon::parse($p['at']) : $at;
                DB::table('smart_ops_events')->updateOrInsert(['site_id' => $site->id, 'pos_audit_id' => (int) $p['audit_id']], [
                    'terminal' => mb_substr($terminal, 0, 40), 'kind' => mb_substr((string) $p['kind'], 0, 30), 'severity' => in_array($p['severity'], ['low', 'medium', 'high'], true) ? $p['severity'] : 'low',
                    'title' => mb_substr((string) ($p['title'] ?? $p['kind']), 0, 120), 'pos_order_id' => $p['order_id'] ?? null, 'place' => isset($p['place']) ? mb_substr((string) $p['place'], 0, 60) : null,
                    'waiter' => isset($p['waiter']) ? mb_substr((string) $p['waiter'], 0, 120) : null, 'actor' => isset($p['actor']) ? mb_substr((string) $p['actor'], 0, 120) : null,
                    'authorised_by' => isset($p['authorised_by']) ? mb_substr((string) $p['authorised_by'], 0, 120) : null, 'reason' => isset($p['reason']) ? mb_substr((string) $p['reason'], 0, 255) : null,
                    'amount_cents' => $p['amount_cents'] ?? null, 'detail' => isset($p['detail']) ? mb_substr((string) $p['detail'], 0, 500) : null, 'occurred_at' => $when,
                    'business_date' => $when->copy()->setTimezone($tz)->toDateString(), 'updated_at' => now(), 'created_at' => now(),
                ]);
                break;
            case 'device.upserted':
            case 'device.removed':
            case 'device.status':
            case 'route.saved':
                app(DeviceSyncIn::class)->apply($site, $terminal, $type, $p, $at);
                break;
            case 'cash.movement':
                CashMovement::updateOrCreate(['site_id' => $site->id, 'pos_movement_id' => (int) $p['movement_id']], [
                    'pos_shift_id' => $p['shift_id'] ?? null, 'type' => (string) $p['type'], 'amount_cents' => (int) $p['amount_cents'], 'reason' => $p['reason'] ?? null, 'occurred_at' => $at,
                ]);
                break;
        }
    }

    /** The POS may say who an order was for (a customer number or card). The payer is the corporate account holder when a card belongs to an authorised person. */
    /** The sale has synced: what it used leaves the revenue storage (or comes back, if it was voided). A stock problem must never lose the sale. */
    private function deplete(Sale $sale): void
    {
        try {
            app(SaleDepletionService::class)->sync($sale->fresh());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function linkCustomer(Sale $sale, string $ref): void
    {
        $ref = trim($ref);
        $found = app(CorporateAccountService::class)->resolve($ref);
        $id = $found ? $found[0]->customer_id : \App\Models\Customer::where('number', $ref)->orWhere('card_number', $ref)->value('id');
        if ($id) {
            $c = app(CustomerService::class)->resolve((int) $id);
            $c && $sale->forceFill(['customer_id' => $c->id])->save();
        }
    }

    /** The POS may say which event an order belongs to (the event number); it must be this site's, and past enquiry. */
    private function linkEvent(Sale $sale, string $number): void
    {
        $id = \App\Models\Event::where('site_id', $sale->site_id)->where('number', trim($number))->whereIn('status', ['confirmed', 'completed', 'invoiced'])->value('id');
        $id && $sale->forceFill(['event_id' => $id])->save();
    }

    /** A payment's refunded amount is always the sum of its refund rows, whichever event arrived first. */
    private function recomputeRefunds(int $siteId, int $paymentId): void
    {
        $pay = SalePayment::where('site_id', $siteId)->where('pos_payment_id', $paymentId)->first();
        if (! $pay) {
            return;                                                                 // the payment has not arrived yet; its refunds are waiting in sale_refunds
        }
        $sum = (int) \App\Models\SaleRefund::where('site_id', $siteId)->where('pos_payment_id', $paymentId)->sum('amount_cents');
        $pay->forceFill(['refunded_cents' => $sum])->save();
        $this->recompute($siteId, (int) $pay->pos_order_id);
    }

    /** Paid and refunded on a sale are always the sums of its payment rows, whichever event arrived first. */
    private function recompute(int $siteId, int $orderId): void
    {
        $pay = SalePayment::where('site_id', $siteId)->where('pos_order_id', $orderId);
        Sale::where('site_id', $siteId)->where('pos_order_id', $orderId)->update(['paid_cents' => (int) (clone $pay)->sum('amount_cents'), 'refunded_cents' => (int) (clone $pay)->sum('refunded_cents')]);
    }

    /** The sale's lines, replaced whole each time the order closes (a re-sent event must not double them). */
    private function lines(Sale $sale, array $lines): void
    {
        SaleLine::where('sale_id', $sale->id)->delete();
        foreach ($lines as $l) {
            if (! is_array($l)) {
                continue;
            }
            SaleLine::create(['sale_id' => $sale->id, 'site_id' => $sale->site_id, 'name' => mb_substr((string) ($l['name'] ?? '?'), 0, 160), 'sku' => isset($l['sku']) ? mb_substr((string) $l['sku'], 0, 60) : null,
                'category' => isset($l['category']) ? mb_substr((string) $l['category'], 0, 80) : null, 'size' => isset($l['size']) ? mb_substr((string) $l['size'], 0, 40) : null,
                'qty' => (float) ($l['qty'] ?? 1), 'unit_cents' => (int) ($l['unit_price_cents'] ?? 0), 'total_cents' => (int) ($l['total_cents'] ?? 0),
                'production_place' => ($l['production_place'] ?? null) ? mb_substr((string) $l['production_place'], 0, 40) : null,
                'chef' => ($l['chef'] ?? null) ? mb_substr((string) $l['chef'], 0, 100) : null, 'prep_seconds' => isset($l['prep_seconds']) && is_numeric($l['prep_seconds']) ? max(0, min(86400, (int) $l['prep_seconds'])) : null,
                'modifiers' => collect($l['modifiers'] ?? [])->filter(fn ($m) => is_array($m) && isset($m['name']))->map(fn ($m) => ['name' => mb_substr((string) $m['name'], 0, 120), 'qty' => (float) ($m['qty'] ?? 1), 'default_qty' => (float) ($m['default_qty'] ?? 0), 'half' => (bool) ($m['half'] ?? false), 'production_place' => ($m['production_place'] ?? null) ? mb_substr((string) $m['production_place'], 0, 40) : null])->values()->all() ?: null]);
        }
    }

    /** Each tax and levy on the sale as the till worked it out, replaced whole so a re-sent sale never doubles. */
    private function taxes(Sale $sale, array $lines): void
    {
        \Illuminate\Support\Facades\DB::table('sale_taxes')->where('sale_id', $sale->id)->delete();
        foreach ($lines as $l) {
            if (! is_array($l) || empty($l['code'])) {
                continue;
            }
            \Illuminate\Support\Facades\DB::table('sale_taxes')->insert(['sale_id' => $sale->id, 'site_id' => $sale->site_id, 'business_date' => $sale->business_date instanceof \DateTimeInterface ? $sale->business_date->format('Y-m-d') : $sale->business_date, 'code' => mb_substr((string) $l['code'], 0, 40),
                'name' => mb_substr((string) ($l['name'] ?? $l['code']), 0, 100), 'kind' => in_array($l['kind'] ?? '', ['tax', 'levy'], true) ? $l['kind'] : 'tax', 'rate' => (float) ($l['rate'] ?? 0),
                'inclusive' => (bool) ($l['inclusive'] ?? false), 'taxable_cents' => (int) ($l['taxable_cents'] ?? 0), 'amount_cents' => (int) ($l['amount_cents'] ?? 0)]);
        }
    }
}
