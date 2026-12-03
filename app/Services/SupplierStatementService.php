<?php

namespace App\Services;

use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierReturn;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** What we owe a supplier, in date order: invoices add, returns credited and payments made take away. Only the sites the user may see are counted. */
class SupplierStatementService
{
    /** @return array{opening: int, rows: list<array<string, mixed>>, closing: int} amounts in cents; positive = we owe */
    public function statement(User $u, Supplier $s, string $from, string $to): array
    {
        $ids = $u->siteIds();
        $scope = fn ($q, $col = 'site_id') => $q->when($ids !== null, fn ($w) => $w->whereIn($col, $ids));
        $ev = [];
        foreach ($scope(SupplierInvoice::where('supplier_id', $s->id)->where('status', '!=', 'void'))->get() as $i) {
            $ev[] = ['date' => $i->invoice_date->toDateString(), 'ref' => 'Invoice '.$i->invoice_no, 'note' => $i->status === 'disputed' ? 'Disputed' : '', 'delta' => (int) $i->stated_total_cents, 'sort' => $i->id];
        }
        foreach ($scope(SupplierReturn::where('supplier_id', $s->id)->where('status', 'posted'))->get() as $r) {
            $ev[] = ['date' => \Illuminate\Support\Carbon::parse($r->posted_at ?? $r->created_at)->toDateString(), 'ref' => 'Return '.$r->number.($r->credit_note_no ? ' (credit note '.$r->credit_note_no.')' : ''), 'note' => '', 'delta' => -(int) $r->credit_cents, 'sort' => $r->id];
        }
        $paid = DB::table('payment_batch_lines as l')->join('payment_batches as b', 'b.id', '=', 'l.payment_batch_id')->join('supplier_invoices as i', 'i.id', '=', 'l.supplier_invoice_id')
            ->where('i.supplier_id', $s->id)->where('b.status', 'paid')->when($ids !== null, fn ($w) => $w->whereIn('i.site_id', $ids))
            ->get(['l.amount_cents', 'b.number', 'b.paid_at', 'b.payment_reference', 'i.invoice_no', 'l.id']);
        foreach ($paid as $p) {
            $ev[] = ['date' => substr((string) $p->paid_at, 0, 10), 'ref' => 'Payment '.$p->number.' for '.$p->invoice_no, 'note' => (string) $p->payment_reference, 'delta' => -(int) $p->amount_cents, 'sort' => $p->id];
        }
        usort($ev, fn ($a, $b) => [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']]);
        $opening = 0;
        $rows = [];
        $run = 0;
        foreach ($ev as $e) {
            if ($e['date'] < $from) {
                $opening += $e['delta'];
                continue;
            }
            if ($e['date'] > $to) {
                continue;
            }
            $rows[] = $e;
        }
        $run = $opening;
        foreach ($rows as &$r) {
            $run += $r['delta'];
            $r['balance'] = $run;
        }

        return ['opening' => $opening, 'rows' => $rows, 'closing' => $run];
    }

    public function csv(array $st, Supplier $s): string
    {
        $f = fopen('php://temp', 'r+');
        fputcsv($f, ['Supplier', $s->name]);
        fputcsv($f, ['Date', 'Reference', 'Note', 'Amount', 'Balance']);
        fputcsv($f, ['', 'Opening balance', '', '', number_format($st['opening'] / 100, 2, '.', '')]);
        foreach ($st['rows'] as $r) {
            fputcsv($f, [$r['date'], $r['ref'], $r['note'], number_format($r['delta'] / 100, 2, '.', ''), number_format($r['balance'] / 100, 2, '.', '')]);
        }
        fputcsv($f, ['', 'Closing balance', '', '', number_format($st['closing'] / 100, 2, '.', '')]);
        rewind($f);

        return stream_get_contents($f);
    }
}
