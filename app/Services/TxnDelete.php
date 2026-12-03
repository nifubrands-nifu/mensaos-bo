<?php

namespace App\Services;

use App\Models\Event;
use App\Models\EventLedger;
use App\Models\Expense;
use App\Models\GoodsReceipt;
use App\Models\PayrollRun;
use App\Models\PettyVoucher;
use App\Models\PurchaseOrder;
use App\Models\Requisition;
use App\Models\StockTransfer;
use App\Models\SupplierInvoice;
use App\Models\TicketOrder;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Delete for transaction documents. Only a document that never touched stock, cash or the ledger can be removed;
 * anything that did is cancelled or voided through its own action so the trail stays whole. Every delete is audited.
 */
class TxnDelete
{
    /** type => [model, permission, statuses that may be deleted, site column (null = every site), label, list route] */
    public const TYPES = [
        'purchase_order' => [PurchaseOrder::class, 'purchasing.manage', ['draft', 'cancelled'], 'site_id', 'purchase order', 'purchasing.orders'],
        'supplier_invoice' => [SupplierInvoice::class, 'purchasing.manage', ['entered'], 'site_id', 'supplier invoice', 'invoices.index'],
        'expense' => [Expense::class, 'finance.manage', ['draft', 'cancelled', 'rejected'], 'site_id', 'expense', 'expenses.index'],
        'stock_transfer' => [StockTransfer::class, 'stock.transfer', ['draft', 'cancelled'], 'from_site_id', 'stock transfer', 'stockctl.transfers'],
        'requisition' => [Requisition::class, 'requisitions.manage', ['draft', 'cancelled', 'rejected'], 'requesting_site_id', 'requisition', 'req.index'],
        'payroll_run' => [PayrollRun::class, 'payroll.manage', ['draft', 'calculated', 'cancelled'], null, 'payroll run', 'payroll.index'],
        'petty_voucher' => [PettyVoucher::class, 'finance.manage', ['draft', 'rejected', 'cancelled'], 'site_id', 'petty cash voucher', 'petty.index'],
        'event' => [Event::class, 'bookings.manage', ['enquiry', 'quoted', 'cancelled'], 'site_id', 'event', 'bq.events'],
    ];

    public static function type(string $type): array
    {
        return self::TYPES[$type] ?? throw new ApiError('Unknown document type.', 'UNKNOWN_TYPE', 404);
    }

    public static function model(string $type, int $id): Model
    {
        return self::type($type)[0]::findOrFail($id);
    }

    public static function listRoute(string $type): string
    {
        return self::type($type)[5];
    }

    /** Why this document cannot be deleted, or null when it can. */
    public static function blocker(User $u, string $type, Model $m): ?string
    {
        [, $perm, $statuses, $siteCol, $label] = self::type($type);
        $own = ($type === 'expense' && (int) $m->claimant_id === $u->id || $type === 'petty_voucher' && (int) $m->requested_by === $u->id) && $u->allows('expenses.claim');
        if (! $u->allows($perm) && ! $own) {
            return "You do not have permission to delete a {$label}.";
        }
        if ($siteCol && ! $u->canSeeSite((int) $m->{$siteCol})) {
            return 'That belongs to a site you cannot work in.';
        }
        if (! in_array($m->status, $statuses, true)) {
            return "A {$m->status} {$label} cannot be deleted. Cancel or void it instead so the record stays.";
        }
        if ($own && $m->status !== 'draft' && ! $u->allows($perm)) {
            return 'You can only delete your own drafts.';
        }

        return match ($type) {
            'purchase_order' => (GoodsReceipt::where('purchase_order_id', $m->id)->exists() ? 'Goods were already received against this order.' : (SupplierInvoice::where('purchase_order_id', $m->id)->exists() ? 'A supplier invoice is linked to this order.' : null)),
            'event' => (EventLedger::where('event_id', $m->id)->exists() ? 'Money was taken for this event; cancel it and refund instead.' : (TicketOrder::where('event_id', $m->id)->exists() ? 'Tickets were sold for this event.' : null)),
            default => null,
        };
    }

    public static function can(User $u, string $type, Model $m): bool
    {
        return self::blocker($u, $type, $m) === null;
    }

    public function delete(User $by, string $type, int $id, ?string $reason = null): string
    {
        $m = self::model($type, $id);
        if ($msg = self::blocker($by, $type, $m)) {
            throw new ApiError($msg, 'NOT_DELETABLE', 409);
        }
        $label = self::type($type)[4];
        $ref = (string) ($m->number ?? $m->invoice_no ?? '#'.$m->id);
        $siteCol = self::type($type)[3];
        DB::transaction(function () use ($m, $type, $by, $reason, $ref, $siteCol) {
            $before = $m->only(['id', 'number', 'status', 'site_id']) + ['ref' => $ref];
            if ($type === 'payroll_run') {
                DB::table('staff_charge_deductions')->where('payroll_run_id', $m->id)->delete();
            }
            $m->delete();
            Audit::record($type.'.deleted', $type, $m->id, $before, null, $reason, $siteCol ? (int) $m->{$siteCol} : null, $by->id);
        });

        return ucfirst($label).' '.$ref.' deleted.';
    }
}
