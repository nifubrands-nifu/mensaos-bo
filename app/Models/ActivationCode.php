<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ActivationCode extends Model
{
    protected $fillable = ['site_id', 'code_hash', 'code_hint', 'expires_at', 'used_at', 'used_by_terminal', 'created_by'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public static function hash(string $code): string
    {
        return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }

    /** Makes a code like K7QM-4XHD-92TB and returns it; only its hash is stored. Older unused codes for the site are withdrawn. */
    public static function issue(Site $site, ?int $by, int $minutes = 60): string
    {
        self::where('site_id', $site->id)->whereNull('used_at')->delete();
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $raw = '';
        for ($i = 0; $i < 12; $i++) {
            $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        self::create(['site_id' => $site->id, 'code_hash' => self::hash($raw), 'code_hint' => substr($raw, -4), 'expires_at' => now()->addMinutes($minutes), 'created_by' => $by]);

        return implode('-', str_split($raw, 4));
    }

    /**
     * One string for the till's setup screen that carries both the address and the one-time code, so nothing is typed into .env and
     * nothing is mistyped: MOS1-<base64url of {"u": address, "c": code, "s": site}>. The POS reads the same format (Install::parseSyncCode).
     */
    public static function syncCode(string $address, string $code, string $siteCode): string
    {
        return 'MOS1-'.rtrim(strtr(base64_encode(json_encode(['u' => rtrim($address, '/'), 'c' => $code, 's' => $siteCode], JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
    }
}
