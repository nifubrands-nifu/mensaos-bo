<?php

namespace App\Services;

use App\Support\ChartDefaults;
use App\Models\CfItem;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\GlAccount;
use App\Models\JournalLine;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;

/** The chart of accounts and cash-flow items. System accounts are found by key; bank and expense-category accounts are created the first time they are needed. */
class ChartService
{
    public const TYPES = ['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'revenue' => 'Revenue', 'expense' => 'Expense'];

    public const CLASSES = ['cash' => 'Cash and bank', 'clearing' => 'Clearing', 'inventory' => 'Inventory', 'payable' => 'Payable', 'receivable' => 'Receivable', 'sales' => 'Sales', 'cogs' => 'Cost of sales', 'staff' => 'Staff costs', 'opex' => 'Operating expenses', 'fixed' => 'Fixed assets', 'other' => 'Other income', 'finance' => 'Finance costs', 'depr' => 'Depreciation', 'tax' => 'Income tax'];

    public const SECTIONS = ['operating' => 'Operating', 'investing' => 'Investing', 'financing' => 'Financing'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /**
     * A standard account by its key. If the book has not got it yet (an older install, or the code was taken by another account), it is made now from
     * the standard chart, so a posting never fails for a missing account. Once it exists it is the store's to rename, renumber and rearrange.
     */
    public static function byKey(string $key): GlAccount
    {
        if ($a = GlAccount::where('system_key', $key)->first()) {
            return $a;
        }
        $d = ChartDefaults::ACCOUNTS[$key] ?? null;
        if (! $d) {
            return GlAccount::where('system_key', $key)->firstOrFail();
        }
        [$code, $name, $type, $class, $cfCode] = $d;
        $taken = $code;
        for ($i = 1; GlAccount::where('code', $taken)->exists(); $i++) {
            $taken = $code.'.'.$i;
        }

        return GlAccount::create(['code' => $taken, 'name' => $name, 'type' => $type, 'class' => $class, 'system_key' => $key, 'cf_item_id' => $cfCode ? CfItem::where('code', $cfCode)->value('id') : null, 'is_active' => true]);
    }

    /** The ledger account behind a cash, bank or petty-cash account (made on first use). */
    public static function forFinancial(FinancialAccount $fa): GlAccount
    {
        $gl = $fa->gl_account_id ? GlAccount::find($fa->gl_account_id) : null;
        if ($gl) {
            return $gl;
        }
        $gl = GlAccount::firstOrCreate(['code' => '11'.str_pad((string) $fa->id, 3, '0', STR_PAD_LEFT)], ['name' => mb_substr('Cash and bank: '.$fa->name, 0, 120), 'type' => 'asset', 'class' => 'cash', 'is_active' => true]);
        $fa->forceFill(['gl_account_id' => $gl->id])->save();

        return $gl;
    }

    /** The expense account for a claim's category (made on first use); no category means general expenses. */
    public static function forCategory(?int $categoryId): GlAccount
    {
        $cat = $categoryId ? ExpenseCategory::find($categoryId) : null;
        if (! $cat) {
            return self::byKey('expenses_general');
        }
        $gl = $cat->gl_account_id ? GlAccount::find($cat->gl_account_id) : null;
        if ($gl) {
            return $gl;
        }
        $gl = GlAccount::firstOrCreate(['code' => '62'.str_pad((string) $cat->id, 3, '0', STR_PAD_LEFT)], ['name' => mb_substr('Expense: '.$cat->name, 0, 120), 'type' => 'expense', 'class' => 'opex', 'is_active' => true]);
        $cat->forceFill(['gl_account_id' => $gl->id])->save();

        return $gl;
    }

    public function balanceCents(GlAccount $a): int
    {
        $r = JournalLine::query()->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->where('journal_entries.status', 'posted')->where('gl_account_id', $a->id)
            ->selectRaw('coalesce(sum(debit_cents),0) as d, coalesce(sum(credit_cents),0) as c')->first();

        return (int) ($a->isDebitNormal() ? $r->d - $r->c : $r->c - $r->d);
    }

    public function save(User $by, ?GlAccount $a, array $in): GlAccount
    {
        $this->need($by, 'accounting.manage');
        $code = trim((string) ($in['code'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        $type = (string) ($in['type'] ?? '');
        $class = ($in['class'] ?? '') === '' ? null : (string) $in['class'];
        if (! preg_match('/^[0-9A-Za-z.\-]{2,20}$/', $code)) {
            $this->fail('code', 'Use 2 to 20 letters, digits, dots or dashes for the code.');
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $this->fail('name', 'Give the account a name.');
        }
        if (! isset(self::TYPES[$type])) {
            $this->fail('type', 'Choose a type.');
        }
        if ($class !== null && ! isset(self::CLASSES[$class])) {
            $this->fail('class', 'Choose a group from the list.');
        }
        if (GlAccount::where('code', $code)->when($a, fn ($q) => $q->where('id', '!=', $a->id))->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $cf = ($in['cf_item_id'] ?? '') === '' ? null : (int) $in['cf_item_id'];
        if ($cf !== null && ! CfItem::where('id', $cf)->where('is_active', true)->exists()) {
            $this->fail('cf_item_id', 'Choose a cash-flow item from the list.');
        }
        $active = ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN);
        if ($a) {
            if ($a->type !== $type && JournalLine::where('gl_account_id', $a->id)->exists()) {
                throw new ApiError('An account with postings cannot change type.', 'BAD_STATE', 409);
            }
            if ($a->system_key && $a->type !== $type) {
                throw new ApiError('A system account cannot change type.', 'BAD_STATE', 409);
            }
            if (! $active && $a->is_active) {
                if ($a->system_key) {
                    throw new ApiError('A system account cannot be switched off.', 'BAD_STATE', 409);
                }
                if ($this->balanceCents($a) !== 0) {
                    throw new ApiError('Clear the balance before switching the account off.', 'BAD_STATE', 409);
                }
            }
        }
        $before = $a?->only(['code', 'name', 'type', 'class', 'cf_item_id', 'is_active']);
        $data = ['code' => $code, 'name' => $name, 'type' => $type, 'class' => $class, 'cf_item_id' => $cf, 'is_active' => $active];
        $a ? $a->update($data) : $a = GlAccount::create($data);
        Audit::record($before ? 'gl_account.update' : 'gl_account.create', 'gl_account', $a->id, $before, $data);

        return $a;
    }

    public function saveCf(User $by, ?CfItem $c, array $in): CfItem
    {
        $this->need($by, 'accounting.manage');
        $code = strtoupper(trim((string) ($in['code'] ?? '')));
        $name = trim((string) ($in['name'] ?? ''));
        $section = (string) ($in['section'] ?? '');
        if (! preg_match('/^[A-Z0-9\-]{2,20}$/', $code)) {
            $this->fail('code', 'Use 2 to 20 capital letters, digits or dashes for the code.');
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $this->fail('name', 'Give the item a name.');
        }
        if (! isset(self::SECTIONS[$section])) {
            $this->fail('section', 'Choose operating, investing or financing.');
        }
        if (CfItem::where('code', $code)->when($c, fn ($q) => $q->where('id', '!=', $c->id))->exists()) {
            $this->fail('code', 'That code is already used.');
        }
        $active = ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN);
        $before = $c?->only(['code', 'name', 'section', 'is_active']);
        $data = ['code' => $code, 'name' => $name, 'section' => $section, 'is_active' => $active];
        $c ? $c->update($data) : $c = CfItem::create($data);
        Audit::record($before ? 'cf_item.update' : 'cf_item.create', 'cf_item', $c->id, $before, $data);

        return $c;
    }
}
