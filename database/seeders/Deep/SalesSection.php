<?php

namespace Database\Seeders\Deep;

use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\LoyaltyAccount;
use App\Models\Site;
use App\Models\User;
use App\Services\GiftCardService;
use App\Services\LoyaltyService;
use App\Services\VoucherService;
use Illuminate\Support\Facades\DB;

/**
 * Sales-side money that DemoSalesService (orders, payments, shifts, cash movements, tips, house charges, refunds, fiscal receipts, write-offs) does
 * not produce: till shift reconciliations and reinstatements, gift cards, vouchers, loyalty, M-Pesa and card-provider settlement, tickets,
 * waiting list, guest messages, reservation deposits, event quotes, invoices and ledger, banquet packages, corporate accounts and their ledger.
 */
final class SalesSection implements Section
{
    public static function key(): string
    {
        return 'sales';
    }

    /** Move rows written after $before to $ago days back. */
    private static function back(string $table, int $before, int $ago, string $col = 'created_at'): void
    {
        DB::table($table)->where('id', '>', $before)->update([$col => now()->subDays($ago)->setTime(mt_rand(9, 21), mt_rand(0, 59))->toDateTimeString()]);
    }

    public static function run(Ctx $c): void
    {
        $owner = User::find($c->owner());
        $sites = $c->siteIds();
        if (! $owner || ! $sites) {
            return;
        }
        $siteId = $sites[0];
        $site = Site::find($siteId);

        $c->step('shift reconciliations and reinstatements', function () use ($c, $owner) {
            if (! $c->has('shift_reconciliations') || DB::table('shift_reconciliations')->exists()) {
                return;
            }
            foreach (DB::table('shifts')->where('status', 'closed')->orderByDesc('id')->limit(40)->get() as $i => $s) {
                $expected = (int) ($s->expected_cents ?? 0);
                if ($expected <= 0) {
                    continue;
                }
                foreach ([['cash', 'Cash', 1.0], ['card', 'Card', 1.0], ['mpesa', 'M-Pesa', 1.0]] as [$kind, $label, $f]) {
                    $system = $kind === 'cash' ? $expected : (int) round($expected * ($kind === 'card' ? 0.6 : 0.4));
                    $diff = $kind === 'cash' ? [0, 0, -5000, 0, 2000, -20000, 0][$i % 7] : [0, 0, 0, -3500][$i % 4];
                    $outcome = $diff === 0 ? 'matched' : ($diff < 0 ? 'shortage' : 'surplus');
                    $rid = $c->ins('shift_reconciliations', ['shift_id' => $s->id, 'kind' => $kind, 'mode_label' => $label, 'system_cents' => $system, 'received_cents' => $system + $diff, 'difference_cents' => $diff, 'outcome' => $outcome,
                        'reason' => $diff ? ($diff < 0 ? 'Change given in error' : 'Tip left in the drawer') : null, 'decided_by' => $diff ? $owner->id : null, 'decided_at' => $diff ? $s->closed_at : null, 'till_reverse' => false]);
                    if ($kind === 'cash' && $diff < -10000 && $c->has('till_reinstatements')) {
                        $c->ins('till_reinstatements', ['site_id' => $s->site_id, 'pos_shift_id' => $s->pos_shift_id, 'reconciliation_id' => $rid, 'amount_cents' => abs($diff), 'created_at' => $s->closed_at]);
                    }
                }
            }
        });

        $c->step('gift cards', function () use ($c, $owner, $site) {
            if (DB::table('gift_cards')->exists()) {
                return;
            }
            $svc = app(GiftCardService::class);
            $before = (int) DB::table('gift_card_ledger')->max('id');
            $beforeC = (int) DB::table('gift_cards')->max('id');
            $cards = [];
            foreach ([['5000', 'cash'], ['2500', 'mpesa'], ['10000', 'card'], ['1000', 'cash'], ['7500', 'mpesa']] as $k => [$amt, $tender]) {
                $cards[] = $svc->activate($owner, $site, $amt, $tender, null, null, now()->addMonths(10 - $k)->toDateString(), null, 'demo-gc-act-'.$k);
            }
            $svc->load($owner, $site, $cards[1], '1500', 'cash', 'demo-gc-load-1');
            $svc->redeem($site, $cards[0], 120000, 'DEMO-ORD-1', 'demo-gc-red-0001');
            $svc->redeem($site, $cards[0], 85000, 'DEMO-ORD-2', 'demo-gc-red-0002');
            $svc->redeem($site, $cards[1], 40000, 'DEMO-ORD-3', 'demo-gc-red-0003');
            $svc->redeem($site, $cards[2], 300000, 'DEMO-ORD-4', 'demo-gc-red-0004');
            $svc->refund($site, $owner, 'demo-gc-red-0003', 'Order voided after payment', 'demo-gc-ref-0003');
            $svc->adjust($owner, $cards[3], '-100', 'Correction: loaded twice');
            $svc->void($owner, $cards[4], 'Card reported lost');
            self::back('gift_card_ledger', $before, 14);
            self::back('gift_cards', $beforeC, 40);
        });

        $c->step('vouchers', function () use ($c, $owner, $site) {
            if (DB::table('vouchers')->exists()) {
                return;
            }
            $svc = app(VoucherService::class);
            $before = (int) DB::table('voucher_redemptions')->max('id');
            $beforeV = (int) DB::table('vouchers')->max('id');
            $pct = $svc->issue($owner, ['kind' => 'percent', 'value' => 10, 'min_spend' => '1000', 'valid_from' => '', 'valid_to' => now()->addDays(60)->toDateString(), 'max_uses' => 100, 'campaign' => 'Weekday lunch 10%'], 1);
            $amt = $svc->issue($owner, ['kind' => 'amount', 'value' => '500', 'min_spend' => '2000', 'valid_to' => now()->addDays(30)->toDateString(), 'max_uses' => 1, 'campaign' => 'Birthday treat'], 6);
            $codes = array_map(fn ($v) => is_array($v) ? ($v['code'] ?? null) : $v->code, array_merge($pct, $amt));
            foreach (DB::table('sales')->where('status', 'closed')->where('total_cents', '>=', 250000)->orderByDesc('id')->limit(5)->get() as $i => $sale) {
                try {
                    $svc->redeem($site, $codes[$i % count($codes)], 'DEMO-V-'.$sale->pos_order_id, (int) $sale->total_cents, 'demo-vr-'.$sale->id.'-'.$i);
                } catch (\Throwable) {
                }
            }
            isset($amt[5]) && $svc->void($owner, is_array($amt[5]) ? \App\Models\Voucher::where('code', $codes[6])->first() : $amt[5], 'Printed with the wrong value');
            self::back('voucher_redemptions', $before, 9);
            self::back('vouchers', $beforeV, 25);
        });

        $c->step('loyalty', function () use ($c, $owner, $sites) {
            if (DB::table('loyalty_accounts')->exists()) {
                return;
            }
            $svc = app(LoyaltyService::class);
            $svc->saveRule($owner, now()->subDays(75)->toDateString(), ['earn_unit' => '100', 'points_per_unit' => 1, 'redeem_value' => '1', 'expiry_months' => 12, 'min_redeem_points' => 100, 'reason' => 'Launch of the loyalty programme']);
            $accounts = [];
            foreach (Customer::where('type', 'person')->orderBy('id')->limit(10)->get() as $cu) {
                $accounts[] = $svc->enroll($owner, $cu);
            }
            // Tie a share of the real sales to these members so accrual has something to earn from.
            $sales = DB::table('sales')->where('status', 'closed')->whereNull('customer_id')->orderBy('id')->limit(120)->pluck('id')->all();
            foreach ($sales as $i => $id) {
                $accounts && $i % 3 === 0 && DB::table('sales')->where('id', $id)->update(['customer_id' => $accounts[$i % count($accounts)]->customer_id]);
            }
            try {
                $svc->accrue();
            } catch (\Throwable $e) {
                $c->failures[] = 'loyalty accrue: '.mb_substr($e->getMessage(), 0, 120);
            }
            if ($accounts) {
                $svc->adjust($owner, $accounts[0], 500, 'Birthday bonus', true);
                $svc->adjust($owner, $accounts[1], 250, 'Apology for a late order', true);
                foreach ([0, 1] as $i) {
                    try {
                        $svc->redeem($accounts[$i], 200, 'DEMO-LOY-'.$i, 'demo-loy-redeem-'.$i, null, $owner->id);
                    } catch (\Throwable) {
                    }
                }
                $svc->setStatus($owner, $accounts[count($accounts) - 1], 'suspended', 'Card reported stolen');
            }
        });

        $c->step('M-Pesa and card settlement', function () use ($c, $owner, $sites) {
            if (DB::table('mpesa_transactions')->exists()) {
                return;
            }
            $i = 0;
            foreach (DB::table('sale_payments')->whereIn('method', ['mpesa', 'M-Pesa', 'mobile', 'mobile_money'])->orderByDesc('id')->limit(30)->get() as $p) {
                $status = ['matched', 'matched', 'matched', 'received', 'failed'][$i % 5];
                $c->ins('mpesa_transactions', ['kind' => $i % 4 === 3 ? 'stk' : 'c2b', 'trans_id' => 'SBK'.strtoupper(substr(md5('mp'.$p->id), 0, 7)), 'checkout_request_id' => $i % 4 === 3 ? 'ws_CO_'.substr(md5('co'.$p->id), 0, 14) : null, 'shortcode' => '174379',
                    'amount_cents' => $p->amount_cents, 'phone_masked' => '2547****'.str_pad((string) (100 + $i * 7), 3, '0', STR_PAD_LEFT), 'payer' => ['Wanjiku M', 'Otieno K', 'Achieng N', 'Mutua P', 'Njeri W'][$i % 5], 'bill_ref' => 'T'.($p->pos_order_id % 40),
                    'trans_time' => $p->paid_at, 'status' => $status === 'matched' ? 'claimed' : $status, 'failure' => $status === 'failed' ? 'Request cancelled by user' : null, 'site_id' => $p->site_id, 'order_ref' => $status === 'matched' ? 'ORD-'.$p->pos_order_id : null, 'claimed_at' => $status === 'matched' ? $p->paid_at : null]);
                $i++;
            }
            foreach ($sites as $sid) {
                $imp = $c->ins('settlement_imports', ['site_id' => $sid, 'provider' => 'Pesapal', 'pos_tender' => 'Card', 'file_name' => 'pesapal-settlement-'.now()->subDays(7)->format('Ymd').'.csv', 'rows_imported' => 14, 'rows_skipped' => 1, 'created_by' => $owner->id, 'created_at' => $c->at(7)]);
                foreach (DB::table('sale_payments')->where('site_id', $sid)->whereIn('method', ['card', 'Card'])->orderByDesc('id')->limit(14)->get() as $k => $p) {
                    $fee = (int) round($p->amount_cents * 0.029);
                    $match = $k % 7 !== 6;
                    $c->ins('provider_transactions', ['settlement_import_id' => $imp, 'site_id' => $sid, 'provider' => 'Pesapal', 'provider_ref' => 'PP'.strtoupper(substr(md5('pp'.$p->id), 0, 9)), 'kind' => 'sale', 'gross_cents' => $p->amount_cents, 'fee_cents' => $fee,
                        'net_cents' => $p->amount_cents - $fee, 'currency' => 'KES', 'authorized_at' => $p->paid_at, 'settled_on' => $c->day(6), 'pos_reference' => $match ? 'ORD-'.$p->pos_order_id : null, 'status' => $match ? 'matched' : 'exception',
                        'exception_reason' => $match ? null : 'No matching till payment', 'sale_payment_id' => $match ? $p->id : null, 'match_basis' => $match ? 'amount_time' : null, 'variance_cents' => 0]);
                }
            }
        });

        $c->step('ticketing', function () use ($c, $owner) {
            if (DB::table('ticket_types')->exists()) {
                return;
            }
            $n = 0;
            foreach (DB::table('events')->orderBy('id')->limit(3)->get() as $k => $e) {
                DB::table('events')->where('id', $e->id)->update(['is_ticketed' => true]);
                $types = [];
                foreach ([['Early bird', 150000, 60], ['General admission', 250000, 140], ['VIP table seat', 600000, 20]] as [$name, $price, $cap]) {
                    $types[] = [$c->ins('ticket_types', ['event_id' => $e->id, 'name' => $name, 'price_cents' => $price, 'capacity' => $cap, 'per_order_max' => 10, 'sales_start' => $c->at(40), 'sales_end' => $e->starts_at, 'is_active' => true]), $price];
                }
                for ($o = 0; $o < 6; $o++) {
                    [$tid, $price] = $types[$o % 3];
                    $qty = $c->between(1, 4);
                    $status = $o === 5 ? 'refunded' : 'paid';
                    $oid = $c->ins('ticket_orders', ['number' => 'TKO-'.str_pad((string) (++$n), 5, '0', STR_PAD_LEFT), 'event_id' => $e->id, 'site_id' => $e->site_id, 'buyer_name' => $c->pick(['Amina Hassan', 'Brian Kiptoo', 'Grace Wambui', 'Dennis Oduor']),
                        'phone' => '07'.$c->between(10000000, 99999999), 'email' => 'buyer'.$n.'@example.com', 'total_cents' => $price * $qty, 'method' => $c->pick(['cash', 'mpesa', 'card']), 'reference' => 'TK'.$n, 'status' => $status,
                        'refund_reason' => $status === 'refunded' ? 'Could not attend' : null, 'refunded_at' => $status === 'refunded' ? $c->at(5) : null, 'channel' => $o % 2 ? 'online' : 'counter', 'paid_at' => $c->at(30 - $o * 3), 'created_by' => $owner->id, 'created_at' => $c->at(30 - $o * 3)]);
                    for ($q = 0; $q < $qty; $q++) {
                        $used = $status === 'paid' && $e->starts_at < now() && $q === 0;
                        $c->ins('tickets', ['code' => strtoupper(substr(md5("t$oid-$q"), 0, 12)), 'ticket_order_id' => $oid, 'event_id' => $e->id, 'ticket_type_id' => $tid, 'holder_name' => 'Guest '.($q + 1), 'price_cents' => $price,
                            'status' => $status === 'refunded' ? 'void' : ($used ? 'used' : 'valid'), 'used_at' => $used ? $e->starts_at : null, 'used_by' => $used ? $owner->id : null]);
                    }
                }
            }
        });

        $c->step('waiting list, guest messages and deposit rules', function () use ($c, $owner, $sites) {
            foreach ($sites as $sid) {
                if (! DB::table('waitlist_entries')->where('site_id', $sid)->exists()) {
                    foreach ([['Kamau party', 4, 25, 'seated'], ['Njeri', 2, 15, 'seated'], ['Ochieng family', 6, 40, 'left'], ['Mwangi', 3, 20, 'waiting'], ['Fatuma', 2, 10, 'notified']] as $i => [$g, $ps, $min, $st]) {
                        $c->ins('waitlist_entries', ['site_id' => $sid, 'guest_name' => $g, 'phone' => '0722'.str_pad((string) (100000 + $i * 111), 6, '0', STR_PAD_LEFT), 'party_size' => $ps, 'quoted_minutes' => $min, 'status' => $st,
                            'notified_at' => in_array($st, ['notified', 'seated'], true) ? $c->at(0, 19, 10) : null, 'closed_at' => in_array($st, ['seated', 'left'], true) ? $c->at(0, 19, 40) : null, 'created_by' => $owner->id, 'created_at' => $c->at(0, 18, 45)]);
                    }
                }
                if (! DB::table('deposit_rules')->where('site_id', $sid)->exists()) {
                    $c->ins('deposit_rules', ['site_id' => $sid, 'name' => 'Large parties on weekends', 'is_active' => true, 'priority' => 10, 'weekdays' => [5, 6, 7], 'min_party' => 8, 'mode' => 'per_guest', 'amount_cents' => 50000, 'max_cents' => 500000, 'hold_hours' => 24, 'refund_policy' => 'until']);
                    $c->ins('deposit_rules', ['site_id' => $sid, 'name' => 'Any party of 12 or more', 'is_active' => true, 'priority' => 20, 'min_party' => 12, 'mode' => 'fixed', 'amount_cents' => 1000000, 'hold_hours' => 48, 'refund_policy' => 'none']);
                }
            }
            if (! DB::table('guest_messages')->exists()) {
                foreach (DB::table('reservations')->orderByDesc('id')->limit(12)->get() as $i => $r) {
                    $c->ins('guest_messages', ['site_id' => $r->site_id, 'reservation_id' => $r->id, 'channel' => $i % 3 ? 'email' : 'sms', 'kind' => ['confirmation', 'reminder', 'deposit_due'][$i % 3], 'to' => $i % 3 ? ($r->email ?? 'guest'.$i.'@example.com') : ($r->phone ?? '0700000000'),
                        'subject' => $i % 3 ? 'Your table at MensaOS' : null, 'body' => 'Hello '.$r->guest_name.', your booking for '.$r->party_size.' is confirmed.', 'status' => $i === 4 ? 'failed' : 'sent', 'attempts' => $i === 4 ? 3 : 1,
                        'last_error' => $i === 4 ? 'Mailbox full' : null, 'dedupe_key' => 'demo-gm-'.$r->id.'-'.$i, 'sent_at' => $c->at(2), 'created_at' => $c->at(2)]);
                }
            }
        });

        $c->step('reservation deposits', function () use ($c, $owner) {
            if (DB::table('reservation_deposit_ledger')->exists()) {
                return;
            }
            foreach (DB::table('reservations')->where('party_size', '>=', 6)->orderBy('id')->limit(8)->get() as $i => $r) {
                $amt = $r->party_size * 50000;
                $c->ins('reservation_deposit_ledger', ['reservation_id' => $r->id, 'site_id' => $r->site_id, 'type' => 'received', 'amount_cents' => $amt, 'method' => $c->pick(['mpesa', 'card', 'cash']), 'reference' => 'DEP'.$r->id, 'actor_id' => $owner->id, 'request_key' => 'demo-dep-'.$r->id, 'created_at' => $c->at(10 + $i)]);
                if ($i % 4 === 3) {
                    $c->ins('reservation_deposit_ledger', ['reservation_id' => $r->id, 'site_id' => $r->site_id, 'type' => 'refunded', 'amount_cents' => $amt, 'method' => 'mpesa', 'reason' => 'Cancelled in time', 'actor_id' => $owner->id, 'request_key' => 'demo-depref-'.$r->id, 'created_at' => $c->at(5)]);
                }
                DB::table('reservations')->where('id', $r->id)->update(['deposit_cents' => $amt, 'deposit_status' => $i % 4 === 3 ? 'refunded' : 'paid']);
            }
        });

        $c->step('banquet packages, venue tables, quotes, invoices and event ledger', function () use ($c, $owner) {
            foreach ([['Wedding package', 'menu', 'Three-course plated dinner, cake cutting, soft drinks', 450000, true, 1600], ['Conference day', 'menu', 'Tea breaks, lunch buffet, projector', 280000, true, 1600], ['Open bar (4 hours)', 'bar', 'House spirits, beer and wine', 350000, true, 1600], ['Venue hire', 'venue', 'Hall hire for the evening', 12000000, false, 1600], ['DJ and sound', 'service', 'Sound system and DJ', 4500000, false, 1600]] as [$n, $k, $d, $p, $pg, $tax]) {
                $c->once('bq_packages', ['name' => $n], ['kind' => $k, 'description' => $d, 'unit_price_cents' => $p, 'per_guest' => $pg, 'tax_bp' => $tax, 'is_active' => true]);
            }
            foreach (DB::table('venues')->get() as $v) {
                if (DB::table('venue_tables')->where('venue_id', $v->id)->exists()) {
                    continue;
                }
                for ($t = 1; $t <= 8; $t++) {
                    $c->ins('venue_tables', ['venue_id' => $v->id, 'label' => 'T'.$t, 'seats' => $t % 3 === 0 ? 8 : 6, 'shape' => $t % 2 ? 'round' : 'square', 'x' => 15 + (($t - 1) % 4) * 22, 'y' => 25 + intdiv($t - 1, 4) * 40, 'is_active' => true]);
                }
            }
            foreach (DB::table('events')->orderBy('id')->limit(8)->get() as $i => $e) {
                $lines = DB::table('event_lines')->where('event_id', $e->id)->get();
                $guests = (int) ($e->guests_final ?? $e->guests_guaranteed ?? $e->guests_expected);
                $sub = 0;
                $tax = 0;
                $json = [];
                foreach ($lines as $l) {
                    $amt = (int) round($l->qty * $l->unit_price_cents * ($l->per_guest ? $guests : 1));
                    $sub += $amt;
                    $tax += (int) round($amt * $l->tax_bp / 10000);
                    $json[] = ['description' => $l->description, 'kind' => $l->kind, 'qty' => (float) $l->qty, 'per_guest' => (bool) $l->per_guest, 'unit_price_cents' => (int) $l->unit_price_cents, 'amount_cents' => $amt];
                }
                if (! $json) {
                    continue;
                }
                if (! DB::table('event_quotes')->where('event_id', $e->id)->exists()) {
                    $c->ins('event_quotes', ['event_id' => $e->id, 'version' => 1, 'status' => 'superseded', 'guests' => $e->guests_expected, 'lines' => $json, 'subtotal_cents' => $sub, 'tax_cents' => $tax, 'total_cents' => $sub + $tax, 'valid_until' => $c->day(30), 'issued_by' => $owner->id, 'created_at' => $c->at(50)]);
                    $c->ins('event_quotes', ['event_id' => $e->id, 'version' => 2, 'status' => in_array($e->status, ['confirmed', 'completed', 'in_progress'], true) ? 'accepted' : 'issued', 'guests' => $guests, 'lines' => $json, 'subtotal_cents' => $sub, 'tax_cents' => $tax, 'total_cents' => $sub + $tax,
                        'valid_until' => $c->day(-20), 'issued_by' => $owner->id, 'accepted_at' => in_array($e->status, ['confirmed', 'completed', 'in_progress'], true) ? $c->at(35) : null, 'created_at' => $c->at(40)]);
                }
                $dep = (int) $e->deposit_required_cents;
                if ($dep > 0 && ! DB::table('event_ledger')->where('event_id', $e->id)->exists()) {
                    $c->ins('event_ledger', ['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => 'deposit', 'amount_cents' => $dep, 'reference' => 'DEP-'.$e->number, 'source_key' => 'demo-evl-dep-'.$e->id, 'user_id' => $owner->id, 'created_at' => $c->at(34)]);
                    if ($e->status === 'completed') {
                        $c->ins('event_ledger', ['event_id' => $e->id, 'site_id' => $e->site_id, 'type' => 'payment', 'amount_cents' => $sub + $tax - $dep, 'reference' => 'BAL-'.$e->number, 'source_key' => 'demo-evl-bal-'.$e->id, 'user_id' => $owner->id, 'created_at' => $c->at(9)]);
                    }
                }
                if ($e->status === 'completed' && ! DB::table('event_invoices')->where('event_id', $e->id)->exists()) {
                    $c->ins('event_invoices', ['number' => 'EVI-'.str_pad((string) $e->id, 5, '0', STR_PAD_LEFT), 'event_id' => $e->id, 'site_id' => $e->site_id, 'customer_id' => $e->customer_id, 'invoice_date' => $c->day(8), 'guests_billed' => $guests, 'lines' => $json,
                        'subtotal_cents' => $sub, 'tax_cents' => $tax, 'total_cents' => $sub + $tax, 'deposits_applied_cents' => $dep, 'charged_to_account_cents' => 0, 'issued_by' => $owner->id, 'created_at' => $c->at(8)]);
                }
            }
        });

        $c->step('corporate accounts, limits and ledger', function () use ($c, $owner, $siteId) {
            if (DB::table('corporate_accounts')->exists()) {
                return;
            }
            foreach (Customer::where('type', 'company')->orderBy('id')->limit(4)->get() as $i => $cu) {
                $limit = [5000000, 2000000, 10000000, 1000000][$i];
                $aid = $c->ins('corporate_accounts', ['number' => 'CA-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), 'customer_id' => $cu->id, 'status' => $i === 3 ? 'suspended' : 'active', 'credit_limit_cents' => $limit, 'offline_limit_cents' => (int) ($limit / 10),
                    'terms_days' => [30, 14, 30, 7][$i], 'billing_ref' => 'PO-'.(900 + $i), 'billing_email' => 'accounts'.$i.'@example.com', 'over_limit' => $i === 2, 'created_by' => $owner->id, 'created_at' => $c->at(80)]);
                foreach (['Finance director', 'Office manager', 'Driver'] as $k => $role) {
                    $c->ins('account_people', ['corporate_account_id' => $aid, 'name' => $role.' '.($i + 1), 'card_number' => 'CORP'.$aid.'0'.$k, 'per_txn_limit_cents' => $k === 2 ? 200000 : null, 'is_active' => true]);
                }
                $bal = 0;
                for ($m = 0; $m < 6; $m++) {
                    $charge = $c->between(150000, 900000);
                    $bal += $charge;
                    $c->ins('customer_ledger', ['corporate_account_id' => $aid, 'type' => 'charge', 'amount_cents' => $charge, 'business_date' => $c->day(60 - $m * 9), 'site_id' => $siteId, 'ref_type' => 'sale', 'reference' => 'Account sale '.($m + 1), 'source_key' => "demo-cl-$aid-c$m", 'user_id' => $owner->id, 'created_at' => $c->at(60 - $m * 9)]);
                    if ($m % 2 === 1) {
                        $pay = (int) ($bal * 0.8);
                        $bal -= $pay;
                        $c->ins('customer_ledger', ['corporate_account_id' => $aid, 'type' => 'payment', 'amount_cents' => -$pay, 'business_date' => $c->day(55 - $m * 9), 'site_id' => $siteId, 'reference' => 'Bank transfer', 'source_key' => "demo-cl-$aid-p$m", 'user_id' => $owner->id, 'created_at' => $c->at(55 - $m * 9)]);
                    }
                }
                $c->ins('account_authorizations', ['corporate_account_id' => $aid, 'site_id' => $siteId, 'order_ref' => 'DEMO-AUTH-'.$aid, 'amount_cents' => 150000, 'idempotency_key' => 'demo-auth-'.$aid, 'status' => $i % 2 ? 'used' : 'open', 'expires_at' => now()->addHours(2), 'used_at' => $i % 2 ? $c->at(1) : null]);
                if ($i < 3) {
                    $c->ins('credit_limit_requests', ['corporate_account_id' => $aid, 'current_cents' => $limit, 'requested_cents' => (int) ($limit * 1.5), 'valid_until' => $i === 1 ? $c->day(-30) : null, 'reverts_to_cents' => $i === 1 ? $limit : null, 'reason' => ['Year-end events season', 'Conference next month', 'Permanent increase after review'][$i],
                        'status' => ['approved', 'pending', 'rejected'][$i], 'requested_by' => $owner->id, 'decided_by' => $i === 1 ? null : $owner->id, 'decided_at' => $i === 1 ? null : $c->at(12), 'decision_note' => $i === 2 ? 'Overdue invoices must be cleared first' : null, 'created_at' => $c->at(15)]);
                }
            }
        });

        $c->step('eTIMS submissions and integration events', function () use ($c, $owner) {
            if (! DB::table('etims_submissions')->exists()) {
                foreach (DB::table('supplier_invoices')->orderBy('id')->limit(8)->get() as $i => $inv) {
                    $st = ['accepted', 'accepted', 'accepted', 'failed', 'pending', 'accepted', 'accepted', 'rejected'][$i];
                    $c->ins('etims_submissions', ['supplier_invoice_id' => $inv->id, 'status' => $st, 'attempts' => $st === 'failed' ? 3 : 1, 'cu_invoice_no' => $st === 'accepted' ? '0100'.str_pad((string) (4000 + $i), 6, '0', STR_PAD_LEFT) : null,
                        'receipt_ref' => $st === 'accepted' ? 'KRA-'.strtoupper(substr(md5('kr'.$inv->id), 0, 10)) : null, 'error' => $st === 'failed' ? 'Gateway timeout' : ($st === 'rejected' ? 'Supplier PIN not registered' : null),
                        'submitted_by' => $owner->id, 'submitted_at' => $st === 'pending' ? null : $c->at(20 - $i), 'created_at' => $c->at(20 - $i)]);
                }
            }
            if ($c->has('integrations') && ! DB::table('integration_events')->exists()) {
                $int = DB::table('integrations')->orderBy('id')->value('id');
                if ($int) {
                    foreach (['push_order', 'push_order', 'pull_menu', 'push_order', 'webhook'] as $i => $act) {
                        $c->ins('integration_events', ['integration_id' => $int, 'correlation_id' => substr(md5("ie$i"), 0, 16), 'action' => $act, 'status' => $i === 3 ? 'failed' : 'succeeded', 'environment' => 'live', 'external_ref' => 'EXT-'.(1000 + $i),
                            'idempotency_key' => 'demo-ie-'.$i, 'retryable' => $i === 3, 'attempts' => $i === 3 ? 2 : 1, 'error_code' => $i === 3 ? 'HTTP_503' : null, 'message' => $i === 3 ? 'Delivery partner unavailable' : 'OK', 'actor_id' => $owner->id, 'created_at' => $c->at(3 - min($i, 3))]);
                    }
                }
            }
        });
    }
}
