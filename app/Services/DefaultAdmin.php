<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * The System Admin every deployment always has: username "Admin", password "Mentoruser@47" until changed, owner of the Back Office and, with
 * the same credentials, signed in at the tills. The tills never make a user of their own: this account reaches each till with the first staff
 * download after it is connected. It is created when missing (after migrations, on every staff download and by `php artisan mentor:ensure-admin`)
 * and kept usable: it cannot be deactivated, demoted or cut off from the Back Office, the tills or any site. An existing password is never reset.
 */
class DefaultAdmin
{
    public const USERNAME = 'Admin';

    public const PASSWORD = 'Mentoruser@47';

    public static function ensure(): ?User
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'username')) {
            return null;
        }
        $u = User::whereRaw('lower(username) = ?', [mb_strtolower(self::USERNAME)])->first();
        if ($u) {
            $fix = [];
            foreach (['pos_access' => true, 'pos_login' => true, 'bo_access' => true, 'is_active' => true, 'all_sites' => true] as $k => $v) {
                $u->{$k} == $v || $fix[$k] = $v;
            }
            $u->role === 'owner' || $fix['role'] = 'owner';
            $u->name === 'Admin' && $fix['name'] = 'System Admin';
            $fix && $u->forceFill($fix)->save();

            return $u;
        }
        $email = 'admin@mentor.local';
        for ($i = 2; User::where('email', $email)->exists(); $i++) {
            $email = "admin{$i}@mentor.local";
        }

        return User::create(['name' => 'System Admin', 'username' => self::USERNAME, 'email' => $email, 'password' => self::PASSWORD, 'role' => 'owner', 'all_sites' => true, 'is_active' => true,
            'bo_access' => true, 'pos_access' => true, 'pos_login' => true]);
    }

    public static function isSystem(User $u): bool
    {
        return mb_strtolower((string) $u->username) === mb_strtolower(self::USERNAME);
    }

    public static function usingDefaultPassword(): bool
    {
        $u = User::whereRaw('lower(username) = ?', [mb_strtolower(self::USERNAME)])->first();

        return $u && \Illuminate\Support\Facades\Hash::check(self::PASSWORD, $u->password);
    }
}
