<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpenseReceipt;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Receipts on expense claims: stored privately with a fingerprint, read for suggestions, and applied to the claim only when the claimant says so. */
class ExpenseReceiptService
{
    private const EXT = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    public function __construct(private readonly ReceiptOcrService $ocr) {}

    public function attach(User $by, Expense $e, UploadedFile $file): ExpenseReceipt
    {
        if ((int) $e->claimant_id !== $by->id) {
            throw new ApiError('Only the person who made the claim can attach receipts.', 'FORBIDDEN', 403);
        }
        if ($e->status !== 'draft') {
            throw new ApiError('Receipts are attached while the claim is a draft.', 'BAD_STATE', 409);
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if (! isset(self::EXT[$ext])) {
            throw ValidationException::withMessages(['file' => 'Attach a jpg, png or pdf.']);
        }
        if ($file->getSize() === 0 || $file->getSize() > 6 * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'The file must be under 6 MB.']);
        }
        if (ExpenseReceipt::where('expense_id', $e->id)->count() >= 10) {
            throw ValidationException::withMessages(['file' => 'A claim can have at most 10 receipts.']);
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $mime = self::EXT[$ext];
        $path = Storage::disk('local')->putFileAs('receipts/'.now()->format('Y/m'), $file, $hash.'-'.$e->id.'.'.$ext);
        $read = $this->ocr->extract(Storage::disk('local')->path($path), $mime);
        $r = ExpenseReceipt::create(['expense_id' => $e->id, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'path' => $path, 'mime' => $mime, 'size_bytes' => $file->getSize(), 'sha256' => $hash, 'ocr_status' => $read['status'], 'ocr_json' => $read['fields'] ?: null, 'uploaded_by' => $by->id]);
        Audit::record('expense.receipt', 'expense', $e->id, null, ['receipt' => $r->id, 'sha256' => $hash, 'ocr' => $read['status']], null, $e->site_id);

        return $r;
    }

    /** Put what the reader found onto the draft claim: total, tax, date and receipt number. Only the fields it found are changed. */
    public function apply(User $by, Expense $e, ExpenseReceipt $r): Expense
    {
        if ((int) $e->claimant_id !== $by->id || (int) $r->expense_id !== (int) $e->id) {
            throw new ApiError('Only the person who made the claim can do that.', 'FORBIDDEN', 403);
        }
        if ($e->status !== 'draft') {
            throw new ApiError('Only a draft can be changed.', 'BAD_STATE', 409);
        }
        $f = (array) $r->ocr_json;
        $upd = [];
        if (isset($f['total']) && is_numeric($f['total']) && (float) $f['total'] > 0) {
            $upd['amount_cents'] = (int) round((float) $f['total'] * 100);
            $upd['tax_cents'] = isset($f['tax']) && is_numeric($f['tax']) && (int) round((float) $f['tax'] * 100) <= $upd['amount_cents'] ? (int) round((float) $f['tax'] * 100) : 0;
        }
        if (isset($f['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['date']) && $f['date'] <= now()->toDateString()) {
            $upd['expense_date'] = $f['date'];
        }
        if (! empty($f['receipt_no'])) {
            $upd['receipt_ref'] = mb_substr((string) $f['receipt_no'], 0, 80);
        }
        if (! $upd) {
            throw new ApiError('The reader found nothing to apply. Enter the figures by hand.', 'BAD_STATE', 409);
        }
        $e->update($upd);
        Audit::record('expense.receipt_applied', 'expense', $e->id, null, $upd, null, $e->site_id);

        return $e;
    }

    public function open(User $by, ExpenseReceipt $r): string
    {
        $e = Expense::findOrFail($r->expense_id);
        if (! app(ExpenseService::class)->canSee($by, $e)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($r->path)) {
            throw new ApiError('The stored receipt is missing.', 'NOT_FOUND', 404);
        }
        $bytes = $disk->get($r->path);
        if (! hash_equals($r->sha256, hash('sha256', $bytes))) {
            Audit::record('expense.receipt_tampered', 'expense', $e->id, null, ['receipt' => $r->id], null, $e->site_id);
            throw new ApiError('The stored receipt no longer matches its fingerprint.', 'INTEGRITY', 409);
        }

        return $bytes;
    }
}
