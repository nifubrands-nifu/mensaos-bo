<?php

namespace App\Services;

use App\Models\ArInvoice;
use App\Models\CorporateAccount;
use App\Models\CustomerLedger;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Invoice-level receivables reports. Delegated to by FinanceReportService. Money is in cents. */
class ArReportService
{
    public const TYPES = [
        'ar_invoice_ageing' => ['Customer invoice ageing', 'Each unpaid customer invoice by how late it is against its due date, with the customer and the amount outstanding.', ['to'], 'finance.view', 'receivables'],
        'unapplied_receipts' => ['Unapplied receipts and deposits', 'Payments, deposits and credit notes held on account that are not yet matched to an invoice.', [], 'finance.view', 'receivables'],
        'invoice_register' => ['Customer invoice register', 'Invoices and credit notes issued in the period, with tax, amount paid and status.', ['from', 'to'], 'finance.view', 'receivables'],
        'reminder_log' => ['Reminder log', 'Overdue reminders sent to customers in the period and whether they could be emailed.', ['from', 'to'], 'finance.view', 'receivables'],
    ];

    private function date(array $p, string $key, string $default): string
    {
        $v = (string) ($p[$key] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : $default;
    }

    public function run(User $u, string $type, array $p): array
    {
        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    private function names(): array
    {
        return CorporateAccount::all()->mapWithKeys(fn ($a) => [$a->id => app(ArService::class)->customerName($a)])->all();
    }

    private function arInvoiceAgeing(User $u, array $p): array
    {
        $to = $this->date($p, 'to', now()->toDateString());
        $names = $this->names();
        $rows = [];
        foreach (ArInvoice::where('status', 'issued')->whereDate('issue_date', '<=', $to)->orderBy('due_date')->get() as $i) {
            $out = $i->outstanding();
            if ($out <= 0) {
                continue;
            }
            $late = (int) Carbon::parse($i->due_date)->diffInDays(Carbon::parse($to), false);
            $k = $late <= 0 ? 'current' : ($late <= 30 ? 'd1_30' : ($late <= 60 ? 'd31_60' : ($late <= 90 ? 'd61_90' : 'd90_plus')));
            $rows[] = ['customer' => $names[$i->corporate_account_id] ?? '', 'invoice' => $i->number, 'due' => $i->due_date->toDateString(), 'late' => max(0, $late), 'current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'total' => $out, $k => $out];
        }

        return ['columns' => ['customer' => ['Customer', 'text'], 'invoice' => ['Invoice', 'text'], 'due' => ['Due', 'date'], 'late' => ['Days late', 'qty'], 'current' => ['Not yet due', 'money'], 'd1_30' => ['1-30 days', 'money'], 'd31_60' => ['31-60 days', 'money'], 'd61_90' => ['61-90 days', 'money'], 'd90_plus' => ['Over 90 days', 'money'], 'total' => ['Outstanding', 'money']],
            'rows' => $rows, 'note' => 'Outstanding is the invoice less payments and credit notes matched to it. Money held on account is on the Unapplied receipts report.'];
    }

    private function unappliedReceipts(User $u, array $p): array
    {
        $svc = app(ArService::class);
        $names = $this->names();
        $rows = [];
        foreach (CustomerLedger::where('amount_cents', '<', 0)->whereIn('type', ['payment', 'credit'])->orderBy('id')->get() as $e) {
            $left = $svc->unallocated($e);
            if ($left > 0) {
                $rows[] = ['customer' => $names[$e->corporate_account_id] ?? '', 'date' => substr((string) $e->business_date, 0, 10), 'type' => $e->type === 'credit' ? 'Credit note or credit' : 'Payment or deposit', 'reference' => (string) $e->reference, 'amount' => -(int) $e->amount_cents, 'unapplied' => $left];
            }
        }

        return ['columns' => ['customer' => ['Customer', 'text'], 'date' => ['Date', 'date'], 'type' => ['Type', 'text'], 'reference' => ['Reference', 'text'], 'amount' => ['Received', 'money'], 'unapplied' => ['Not yet matched', 'money']], 'rows' => $rows, 'note' => 'Deposits and prepayments wait here until an invoice is issued to match them.'];
    }

    private function invoiceRegister(User $u, array $p): array
    {
        $from = $this->date($p, 'from', now()->startOfMonth()->toDateString());
        $to = $this->date($p, 'to', now()->toDateString());
        $names = $this->names();
        $rows = [];
        foreach (ArInvoice::whereIn('status', ['issued', 'void'])->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->orderBy('issue_date')->get() as $i) {
            $rows[] = ['date' => $i->issue_date->toDateString(), 'doc' => $i->number, 'customer' => $names[$i->corporate_account_id] ?? '', 'net' => (int) $i->subtotal_cents, 'tax' => (int) $i->tax_cents, 'total' => (int) $i->total_cents, 'paid' => (int) $i->settled_cents, 'status' => $i->status === 'void' ? 'Void' : ($i->outstanding() <= 0 ? 'Paid' : 'Open')];
        }
        foreach (DB::table('ar_credit_notes')->whereDate('issue_date', '>=', $from)->whereDate('issue_date', '<=', $to)->orderBy('issue_date')->get() as $c) {
            $rows[] = ['date' => $c->issue_date, 'doc' => $c->number, 'customer' => $names[$c->corporate_account_id] ?? '', 'net' => -(int) $c->subtotal_cents, 'tax' => -(int) $c->tax_cents, 'total' => -(int) $c->total_cents, 'paid' => 0, 'status' => 'Credit note'];
        }
        usort($rows, fn ($a, $b) => [$a['date'], $a['doc']] <=> [$b['date'], $b['doc']]);

        return ['columns' => ['date' => ['Date', 'date'], 'doc' => ['Document', 'text'], 'customer' => ['Customer', 'text'], 'net' => ['Net', 'money'], 'tax' => ['Tax', 'money'], 'total' => ['Total', 'money'], 'paid' => ['Paid or credited', 'money'], 'status' => ['Status', 'text']], 'rows' => $rows, 'note' => 'Credit notes are shown as negatives.'];
    }

    private function reminderLog(User $u, array $p): array
    {
        $from = $this->date($p, 'from', now()->startOfMonth()->toDateString());
        $to = $this->date($p, 'to', now()->toDateString());
        $rows = DB::table('ar_reminders as r')->join('ar_invoices as i', 'i.id', '=', 'r.ar_invoice_id')->whereDate('r.created_at', '>=', $from)->whereDate('r.created_at', '<=', $to)->orderBy('r.created_at')
            ->get(['r.created_at', 'i.number', 'r.stage', 'r.status', 'r.sent_to'])->map(fn ($r) => ['date' => substr((string) $r->created_at, 0, 10), 'invoice' => $r->number, 'stage' => (int) $r->stage, 'status' => str_replace('_', ' ', $r->status), 'to' => (string) $r->sent_to])->all();

        return ['columns' => ['date' => ['Date', 'date'], 'invoice' => ['Invoice', 'text'], 'stage' => ['Reminder no.', 'qty'], 'status' => ['Result', 'text'], 'to' => ['Sent to', 'text']], 'rows' => $rows, 'note' => ''];
    }
}
