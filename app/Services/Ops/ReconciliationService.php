<?php

namespace App\Services\Ops;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reports must reconcile to their source records. These checks recompute every derived figure from the append-only records and
 * compare: the journal balances, stock balances equal their ledger, sale paid/refunded equal their payment rows, stored balances
 * are not negative, and receipts add up to what purchase orders show. Read-only: nothing is repaired automatically.
 * Result per check: pass | warn | fail, with a plain sentence and up to five example ids.
 */
class ReconciliationService
{
    /** @return array{status: string, checks: list<array<string, mixed>>, at: string} */
    public function run(): array
    {
        $out = [];
        foreach (['journal_balanced', 'journal_lines_one_sided', 'journal_not_empty', 'trial_balance', 'stock_balances_vs_ledger', 'sale_payments_vs_sales', 'refunds_within_payments',
            'gift_cards_not_negative', 'loyalty_not_negative', 'vouchers_within_limit', 'po_receipts_vs_lines', 'po_over_received', 'failed_pos_events'] as $k) {
            try {
                $out[] = ['key' => $k] + $this->{'check_'.$k}();
            } catch (Throwable $e) {
                $out[] = ['key' => $k, 'title' => $k, 'status' => 'fail', 'detail' => 'The check could not run: '.Redactor::text(mb_substr($e->getMessage(), 0, 160)), 'examples' => []];
            }
        }
        $status = in_array('fail', array_column($out, 'status'), true) ? 'fail' : (in_array('warn', array_column($out, 'status'), true) ? 'warn' : 'pass');
        $r = ['status' => $status, 'checks' => $out, 'at' => now()->toIso8601String()];
        Setting::put('reconcile_last', ['status' => $status, 'at' => $r['at'], 'failed' => collect($out)->where('status', 'fail')->pluck('key')->values()->all(), 'warned' => collect($out)->where('status', 'warn')->pluck('key')->values()->all()]);

        return $r;
    }

    private function res(string $title, array $bad, string $okText, string $badText, string $status = 'fail'): array
    {
        return $bad ? ['title' => $title, 'status' => $status, 'detail' => count($bad) >= 100 ? '100+ '.$badText : count($bad).' '.$badText, 'examples' => array_slice($bad, 0, 5)]
            : ['title' => $title, 'status' => 'pass', 'detail' => $okText, 'examples' => []];
    }

    private function check_journal_balanced(): array
    {
        $bad = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.status', 'posted')
            ->groupBy('journal_lines.journal_entry_id')->havingRaw('sum(journal_lines.debit_cents) <> sum(journal_lines.credit_cents)')->limit(100)->pluck('journal_lines.journal_entry_id')->all();

        return $this->res('Every posted journal balances', $bad, 'Debits equal credits in every posted entry.', 'posted entries where debits differ from credits (entry ids shown).');
    }

    private function check_journal_lines_one_sided(): array
    {
        $bad = DB::table('journal_lines')->where(fn ($q) => $q->where(fn ($w) => $w->where('debit_cents', '>', 0)->where('credit_cents', '>', 0))->orWhere(fn ($w) => $w->where('debit_cents', 0)->where('credit_cents', 0)))->limit(100)->pluck('id')->all();

        return $this->res('Journal lines are one-sided', $bad, 'Every line is either a debit or a credit.', 'journal lines with both or neither side set (line ids shown).');
    }

    private function check_journal_not_empty(): array
    {
        $bad = DB::table('journal_entries')->where('status', 'posted')->whereNotExists(fn ($q) => $q->from('journal_lines')->whereColumn('journal_lines.journal_entry_id', 'journal_entries.id'))->limit(100)->pluck('id')->all();

        return $this->res('Posted journals have lines', $bad, 'No posted entry is empty.', 'posted entries with no lines (entry ids shown).');
    }

    private function check_trial_balance(): array
    {
        $r = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.status', 'posted')
            ->selectRaw('coalesce(sum(journal_lines.debit_cents),0) d, coalesce(sum(journal_lines.credit_cents),0) c')->first();

        return (int) $r->d === (int) $r->c ? ['title' => 'Trial balance', 'status' => 'pass', 'detail' => 'Total debits equal total credits ('.number_format((int) $r->d / 100, 2).').', 'examples' => []]
            : ['title' => 'Trial balance', 'status' => 'fail', 'detail' => 'Total debits '.number_format((int) $r->d / 100, 2).' differ from credits '.number_format((int) $r->c / 100, 2).'.', 'examples' => []];
    }

    private function check_stock_balances_vs_ledger(): array
    {
        $led = DB::table('stock_ledger')->whereNotNull('storage_id')->groupBy('storage_id', 'stock_item_id')->selectRaw('storage_id, stock_item_id, sum(qty) q')->get()->keyBy(fn ($r) => $r->storage_id.':'.$r->stock_item_id);
        $bal = DB::table('stock_balances')->get()->keyBy(fn ($r) => $r->storage_id.':'.$r->stock_item_id);
        $bad = [];
        foreach ($led->keys()->merge($bal->keys())->unique() as $k) {
            if (abs((float) ($led[$k]->q ?? 0) - (float) ($bal[$k]->qty ?? 0)) > 0.0006) {
                $bad[] = $k.' (ledger '.round((float) ($led[$k]->q ?? 0), 3).', balance '.round((float) ($bal[$k]->qty ?? 0), 3).')';
            }
        }

        return $this->res('Stock balances equal the stock ledger', $bad, 'Every storage/item balance equals the sum of its ledger rows.', 'storage/item pairs where the balance differs from the ledger (storage:item shown).');
    }

    private function check_sale_payments_vs_sales(): array
    {
        $pay = DB::table('sale_payments')->groupBy('site_id', 'pos_order_id')->selectRaw('site_id, pos_order_id, sum(amount_cents) p, sum(refunded_cents) r')->get()->keyBy(fn ($r) => $r->site_id.':'.$r->pos_order_id);
        $bad = [];
        foreach (DB::table('sales')->select('id', 'site_id', 'pos_order_id', 'paid_cents', 'refunded_cents')->orderBy('id')->cursor() as $s) {
            $p = $pay[$s->site_id.':'.$s->pos_order_id] ?? null;
            if ((int) $s->paid_cents !== (int) ($p->p ?? 0) || (int) $s->refunded_cents !== (int) ($p->r ?? 0)) {
                $bad[] = 'sale #'.$s->id;
                if (count($bad) >= 100) {
                    break;
                }
            }
        }

        return $this->res('Sale paid and refunded equal their payments', $bad, 'Every sale shows exactly what its payment rows add up to.', 'sales whose paid or refunded amount differs from their payments (sale ids shown).');
    }

    private function check_refunds_within_payments(): array
    {
        $bad = DB::table('sale_payments')->whereColumn('refunded_cents', '>', 'amount_cents')->limit(100)->pluck('id')->all();

        return $this->res('Refunds never exceed the payment', $bad, 'No payment is refunded for more than it took.', 'payments refunded for more than they took (payment ids shown).');
    }

    private function check_gift_cards_not_negative(): array
    {
        $bad = DB::table('gift_card_ledger')->groupBy('gift_card_id')->havingRaw('sum(amount_cents) < 0')->limit(100)->pluck('gift_card_id')->all();

        return $this->res('Gift card balances', $bad, 'No gift card has a negative balance.', 'gift cards with a negative balance (card ids shown).');
    }

    private function check_loyalty_not_negative(): array
    {
        $bad = DB::table('loyalty_ledger')->groupBy('loyalty_account_id')->havingRaw('sum(points) < 0')->limit(100)->pluck('loyalty_account_id')->all();

        return $this->res('Loyalty balances', $bad, 'No loyalty account has negative points.', 'loyalty accounts with negative points (account ids shown).', 'warn');
    }

    private function check_vouchers_within_limit(): array
    {
        $bad = DB::table('vouchers')->whereColumn('uses', '>', 'max_uses')->limit(100)->pluck('code')->all();

        return $this->res('Voucher use limits', $bad, 'No voucher was used more often than allowed.', 'vouchers used more than their limit (codes shown).');
    }

    private function check_po_receipts_vs_lines(): array
    {
        $rec = DB::table('goods_receipt_lines')->groupBy('purchase_order_line_id')->selectRaw('purchase_order_line_id, sum(qty) q')->pluck('q', 'purchase_order_line_id');
        $bad = [];
        foreach (DB::table('purchase_order_lines')->select('id', 'received_qty')->orderBy('id')->cursor() as $l) {
            if (abs((float) $l->received_qty - (float) ($rec[$l->id] ?? 0)) > 0.0006) {
                $bad[] = 'line #'.$l->id;
                if (count($bad) >= 100) {
                    break;
                }
            }
        }

        return $this->res('Purchase order received quantities equal the receipts', $bad, 'Every line shows what its receipts add up to.', 'order lines whose received quantity differs from their receipts (line ids shown).', 'warn');
    }

    private function check_po_over_received(): array
    {
        $bad = DB::table('purchase_order_lines')->whereColumn('received_qty', '>', 'qty')->limit(100)->pluck('id')->all();

        return $this->res('Nothing received beyond the order', $bad, 'No line received more than was ordered.', 'order lines received beyond the ordered quantity (line ids shown).', 'warn');
    }

    private function check_failed_pos_events(): array
    {
        $n = DB::table('pos_events')->where('status', 'failed')->count();

        return $n ? ['title' => 'Events from tills', 'status' => 'fail', 'detail' => $n.' till event(s) failed to process and are not in the reports.', 'examples' => DB::table('pos_events')->where('status', 'failed')->orderByDesc('id')->limit(5)->pluck('event_id')->all()]
            : ['title' => 'Events from tills', 'status' => 'pass', 'detail' => 'Every received till event was processed or deliberately ignored.', 'examples' => []];
    }
}
