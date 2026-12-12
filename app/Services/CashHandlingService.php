<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\AccountEntryDocument;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\Shift;
use App\Models\ShiftCashPlacement;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Where cash goes once a shift is accepted, and how it leaves a safe.
 *
 *  - placing a shift's cash: into a safe, or banked to a bank account, with the bank reference and a photo or scan of the slip
 *  - withdrawing from a safe: to top up petty cash, to bank it, to pay for something (an expense category), or for any other reason
 *
 * Every movement is an account entry, so the books pick it up: a placement clears the shift's cash-in-transit, a transfer moves between accounts,
 * a payment is an expense, and anything else waits in suspense for a journal to classify it.
 */
class CashHandlingService
{
    public const PURPOSES = ['petty_top_up' => 'Top up petty cash', 'banking' => 'Bank it', 'payment' => 'Pay for something', 'other' => 'Another reason'];

    private const EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    public function __construct(private readonly FinanceService $fin, private readonly ShiftPostingService $posting) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private static function cents(mixed $v, string $field): int
    {
        if (! is_numeric($v) || (float) $v <= 0 || (float) $v > 1000000000) {
            throw ValidationException::withMessages([$field => 'Enter an amount above zero.']);
        }

        return (int) round((float) $v * 100);
    }

    /** Cash the shift put into the books (the cash-in-transit it posted) and how much of it has been placed so far. @return array{collected: int, placed: int, left: int} */
    public function position(Shift $s): array
    {
        $collected = $s->review_status === 'verified' ? max(0, (int) ($this->posting->journal($s)['cash_clearing'] ?? 0)) : 0;
        $placed = (int) ShiftCashPlacement::where('shift_id', $s->id)->whereNull('reversed_at')->sum('amount_cents');

        return ['collected' => $collected, 'placed' => $placed, 'left' => max(0, $collected - $placed)];
    }

    /** Accepted shifts whose cash has not all been placed. @return list<array{shift: Shift, left: int}> */
    public function outstanding(User $u, int $limit = 50): array
    {
        $out = [];
        foreach (Shift::where('review_status', 'verified')->where('status', 'closed')->orderByDesc('closed_at')->limit(400)->get() as $s) {
            if (! $u->canSeeSite($s->site_id)) {
                continue;
            }
            $p = $this->position($s);
            if ($p['left'] > 0) {
                $out[] = ['shift' => $s, 'left' => $p['left']];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** Safes and bank accounts a shift's cash can go to (same site, or head office). */
    public function targets(User $u, ?int $siteId)
    {
        return FinancialAccount::where('is_active', true)->whereIn('kind', ['safe', 'bank'])->where(fn ($q) => $q->whereNull('site_id')->orWhere('site_id', $siteId))->orderBy('kind')->orderBy('name')->get()
            ->filter(fn ($a) => $this->fin->canSee($u, $a))->values();
    }

    public function place(User $by, Shift $s, int $accountId, mixed $amount, ?string $reference, ?string $note, ?UploadedFile $slip): ShiftCashPlacement
    {
        if (! $by->allows('shifts.verify') && ! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $by->canSeeSite($s->site_id)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $c = self::cents($amount, 'amount');

        return DB::transaction(function () use ($by, $s, $accountId, $c, $reference, $note, $slip) {
            $s = Shift::lockForUpdate()->findOrFail($s->id);
            if ($s->review_status !== 'verified') {
                throw new ApiError('Accept the shift first; its cash is placed after it has been accepted.', 'BAD_STATE', 409);
            }
            $pos = $this->position($s);
            if ($c > $pos['left']) {
                $this->fail('amount', 'Only '.number_format($pos['left'] / 100, 2).' of this shift\'s cash is still to be placed.');
            }
            $a = FinancialAccount::lockForUpdate()->findOrFail($accountId);
            if (! in_array($a->kind, ['safe', 'bank'], true) || ! $a->is_active || ! $this->fin->canSee($by, $a) || ($a->site_id && $a->site_id !== $s->site_id)) {
                $this->fail('account', 'Choose a safe or bank account of this site.');
            }
            $ref = $reference !== null ? mb_substr(trim($reference), 0, 80) : '';
            if ($a->kind === 'bank' && $ref === '') {
                $this->fail('reference', 'Enter the bank reference or slip number.');
            }
            if ($a->kind === 'bank' && ! $slip) {
                $this->fail('slip', 'Attach the banking slip (a photo or a PDF).');
            }
            $e = $this->fin->postEntry($a, $c, 'shift_deposit', $by, ['ref_type' => 'shift', 'ref_id' => $s->id, 'reference' => $ref !== '' ? $ref : null,
                'reason' => 'Cash of shift '.$s->pos_shift_id.($s->cashier ? ' ('.$s->cashier.')' : '').($a->kind === 'bank' ? ' banked' : ' put in the safe')]);
            $p = ShiftCashPlacement::create(['shift_id' => $s->id, 'financial_account_id' => $a->id, 'kind' => $a->kind, 'amount_cents' => $c, 'reference' => $ref !== '' ? $ref : null,
                'note' => $note ? mb_substr(trim($note), 0, 250) : null, 'account_entry_id' => $e->id, 'user_id' => $by->id]);
            $slip && $this->attach($by, $e, $slip);
            Audit::record('shift.cash_placed', 'shift', $s->id, null, ['account' => $a->id, 'kind' => $a->kind, 'amount_cents' => $c, 'entry' => $e->id], $note, $s->site_id);

            return $p;
        });
    }

    /** Undo a placement (it was put in the wrong account, say): the entry is reversed and the cash is to be placed again. */
    public function undoPlacement(User $by, ShiftCashPlacement $p, string $reason): void
    {
        if (! $by->allows('finance.approve')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if ($p->reversed_at) {
            throw new ApiError('That placement was already undone.', 'BAD_STATE', 409);
        }
        DB::transaction(function () use ($by, $p, $reason) {
            $this->fin->reverse($by, (int) $p->account_entry_id, $reason);
            $p->update(['reversed_at' => now()]);
        });
    }

    /**
     * Take money out of a safe. petty_top_up and banking go to another account of yours (banking needs the bank reference and slip); payment
     * is an expense in the chosen category; other needs a reason and waits in suspense until a journal classifies it.
     *
     * @return list<AccountEntry>
     */
    public function withdraw(User $by, FinancialAccount $safe, string $purpose, mixed $amount, ?int $toId, ?int $categoryId, ?string $payee, ?string $reference, ?string $reason, ?UploadedFile $slip): array
    {
        if (! $by->allows('finance.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if ($safe->kind !== 'safe') {
            $this->fail('purpose', 'Only a safe is withdrawn from here.');
        }
        if (! isset(self::PURPOSES[$purpose])) {
            $this->fail('purpose', 'Choose what the money is for.');
        }
        $c = self::cents($amount, 'amount');
        $reason = trim((string) $reason);
        $reference = $reference !== null ? mb_substr(trim($reference), 0, 80) : '';

        return DB::transaction(function () use ($by, $safe, $purpose, $c, $toId, $categoryId, $payee, $reference, $reason, $slip) {
            $safe = FinancialAccount::lockForUpdate()->findOrFail($safe->id);
            if (! $this->fin->canSee($by, $safe)) {
                throw new ApiError('That account is not available to you.', 'FORBIDDEN', 403);
            }
            if ($purpose === 'petty_top_up' || $purpose === 'banking') {
                $to = $toId ? FinancialAccount::find($toId) : null;
                $want = $purpose === 'banking' ? 'bank' : 'petty';
                if (! $to || $to->kind !== $want) {
                    $this->fail('to', $purpose === 'banking' ? 'Choose the bank account.' : 'Choose the petty cash account.');
                }
                if ($purpose === 'banking') {
                    $reference === '' && $this->fail('reference', 'Enter the bank reference or slip number.');
                    ! $slip && $this->fail('slip', 'Attach the banking slip (a photo or a PDF).');
                }
                [$out, $in] = $this->fin->transfer($by, $safe->id, $to->id, $c / 100, $reference !== '' ? $reference : null, $reason !== '' ? $reason : self::PURPOSES[$purpose]);
                $slip && $this->attach($by, $in, $slip) && $this->attach($by, $out, $slip, true);

                return [$out, $in];
            }
            if ($purpose === 'payment') {
                $cat = $categoryId ? ExpenseCategory::find($categoryId) : null;
                ! $cat && $this->fail('category', 'Choose what the payment was for.');
                trim((string) $payee) === '' && $this->fail('payee', 'Enter who was paid.');
                $e = $this->fin->postEntry($safe, -$c, 'safe_payment', $by, ['ref_type' => 'expense_category', 'ref_id' => $cat->id, 'reference' => $reference !== '' ? $reference : null,
                    'reason' => mb_substr('Paid '.trim((string) $payee).($reason !== '' ? ': '.$reason : ''), 0, 255)]);
            } else {
                $reason === '' && $this->fail('reason', 'Give the reason for taking the money out.');
                $e = $this->fin->postEntry($safe, -$c, 'withdrawal', $by, ['reference' => $reference !== '' ? $reference : null, 'reason' => mb_substr($reason, 0, 255)]);
            }
            $slip && $this->attach($by, $e, $slip);
            Audit::record('safe.withdraw', 'financial_account', $safe->id, null, ['purpose' => $purpose, 'amount_cents' => $c, 'entry' => $e->id], $reason !== '' ? $reason : null, $safe->site_id);

            return [$e];
        });
    }

    /** Keep a banking slip or voucher against an entry. */
    public function attach(User $by, AccountEntry $e, UploadedFile $file, bool $reuse = false): bool
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if (! isset(self::EXT[$ext]) || $file->getSize() === 0 || $file->getSize() > 8 * 1024 * 1024) {
            $this->fail('slip', 'Attach a jpg, png or pdf under 8 MB.');
        }
        if (AccountEntryDocument::where('account_entry_id', $e->id)->count() >= 10) {
            $this->fail('slip', 'An entry can have at most 10 documents.');
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $path = Storage::disk('local')->putFileAs('account-docs/'.now()->format('Y/m'), $file, $hash.'-'.$e->id.'.'.$ext);
        AccountEntryDocument::create(['account_entry_id' => $e->id, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'path' => $path, 'mime' => self::EXT[$ext], 'size_bytes' => (int) $file->getSize(), 'sha256' => $hash, 'user_id' => $by->id]);

        return true;
    }
}
