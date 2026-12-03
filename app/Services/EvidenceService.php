<?php

namespace App\Services;

use App\Models\AuditEvidence;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Audit evidence: files attached to a journal, a month-end close, an invoice or an alert. Stored privately with their SHA-256 and never changed or deleted. */
class EvidenceService
{
    public const SUBJECTS = ['journal_entry' => 'Journal', 'close_period' => 'Month-end close (YYYY-MM)', 'supplier_invoice' => 'Supplier invoice', 'ar_invoice' => 'Customer invoice', 'control_alert' => 'Control alert', 'other' => 'Other'];

    private const EXT = ['pdf', 'png', 'jpg', 'jpeg', 'csv', 'xlsx', 'docx', 'txt'];

    public function attach(User $by, string $type, ?string $key, string $title, UploadedFile $file): AuditEvidence
    {
        if (! $by->allows('accounting.post')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $title = trim($title);
        $key = $key === null ? null : trim($key);
        if (! isset(self::SUBJECTS[$type])) {
            throw ValidationException::withMessages(['subject_type' => 'Choose what it is evidence for.']);
        }
        if ($type !== 'other' && ($key === null || $key === '' || mb_strlen($key) > 40)) {
            throw ValidationException::withMessages(['subject_key' => 'Say which one (its number, or the month for a close).']);
        }
        if ($type === 'close_period' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $key)) {
            throw ValidationException::withMessages(['subject_key' => 'Use the month like 2026-10.']);
        }
        if ($title === '' || mb_strlen($title) > 150) {
            throw ValidationException::withMessages(['title' => 'Give the file a title.']);
        }
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, self::EXT, true)) {
            throw ValidationException::withMessages(['file' => 'Upload a '.implode(', ', self::EXT).' file.']);
        }
        if ($file->getSize() > 8 * 1024 * 1024 || $file->getSize() === 0) {
            throw ValidationException::withMessages(['file' => 'The file must be between 1 byte and 8 MB.']);
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $path = Storage::disk('local')->putFileAs('evidence/'.now()->format('Y/m'), $file, $hash.'-'.now()->format('His').'.'.$ext);
        $e = AuditEvidence::create(['subject_type' => $type, 'subject_key' => $key, 'title' => $title, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 200), 'path' => $path, 'mime' => $file->getClientMimeType(), 'size_bytes' => $file->getSize(), 'sha256' => $hash, 'uploaded_by' => $by->id]);
        Audit::record('evidence.attach', 'audit_evidence', $e->id, null, ['subject' => $type.':'.$key, 'sha256' => $hash]);

        return $e;
    }

    /** The stored bytes, after checking they still match what was uploaded. */
    public function open(User $by, AuditEvidence $e): string
    {
        if (! $by->allows('accounting.view')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($e->path)) {
            throw new ApiError('The stored file is missing.', 'NOT_FOUND', 404);
        }
        $bytes = $disk->get($e->path);
        if (! hash_equals($e->sha256, hash('sha256', $bytes))) {
            Audit::record('evidence.tampered', 'audit_evidence', $e->id, null, ['expected' => $e->sha256]);
            throw new ApiError('The stored file no longer matches its fingerprint. It has been changed since it was uploaded.', 'INTEGRITY', 409);
        }
        Audit::record('evidence.open', 'audit_evidence', $e->id);

        return $bytes;
    }
}
