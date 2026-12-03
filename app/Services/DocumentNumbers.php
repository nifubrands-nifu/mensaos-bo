<?php

namespace App\Services;

use App\Models\Site;
use Illuminate\Support\Facades\DB;

/** Gap-free numbers per document type and site: RTS-AAA-000001. Call inside the transaction that creates the document, so a rollback gives the number back. */
class DocumentNumbers
{
    public static function next(string $type, int $siteId): string
    {
        $row = DB::table('document_sequences')->where('doc_type', $type)->where('site_id', $siteId)->lockForUpdate()->first();
        if (! $row) {
            try {
                DB::table('document_sequences')->insert(['doc_type' => $type, 'site_id' => $siteId, 'last_no' => 0]);
            } catch (\Throwable) {
                // another request created it first
            }
        }
        DB::table('document_sequences')->where('doc_type', $type)->where('site_id', $siteId)->increment('last_no');
        $n = (int) DB::table('document_sequences')->where('doc_type', $type)->where('site_id', $siteId)->lockForUpdate()->value('last_no');

        return $type.'-'.strtoupper((string) Site::whereKey($siteId)->value('code')).'-'.str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }
}
