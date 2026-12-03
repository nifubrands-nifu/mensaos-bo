<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    protected $fillable = ['key', 'value'];

    public static function get(string $key): mixed
    {
        $row = self::find($key);
        $default = config("backoffice.settings.$key");

        return $row ? json_decode((string) $row->value, true) : $default;
    }

    /**
     * Must someone else approve what this person prepared? The policy applies to everyone except the Owner, who has full rights and
     * can create and approve their own work. (Every approval is still recorded in the audit trail.)
     */
    public static function needsSecond(\App\Models\User $by): bool
    {
        return (bool) self::get('require_second_approver') && ! $by->isOwner();
    }

    public static function put(string $key, mixed $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => json_encode($value)]);
    }
}
