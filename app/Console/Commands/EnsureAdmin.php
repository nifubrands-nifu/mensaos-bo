<?php

namespace App\Console\Commands;

use App\Services\DefaultAdmin;
use Illuminate\Console\Command;

class EnsureAdmin extends Command
{
    protected $signature = 'mentor:ensure-admin';

    protected $description = 'Create the default Admin user if it is missing (every deployment has one)';

    public function handle(): int
    {
        $before = \App\Models\User::whereRaw('lower(username) = ?', ['admin'])->exists();
        $u = DefaultAdmin::ensure();
        $this->info($u ? ($before ? 'The Admin user is in place.' : 'Created the Admin user.') : 'The users table is not ready yet. Run the migrations first.');

        return $u ? self::SUCCESS : self::FAILURE;
    }
}
