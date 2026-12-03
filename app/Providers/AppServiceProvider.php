<?php

namespace App\Providers;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(\App\Services\DimensionService::class);
    }

    public function boot(): void
    {
        Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, fn () => \App\Services\AuthorityService::flushRefused());
        // A just-created model does not know the defaults the database filled in (status 'draft', 'active', ...), so code
        // that reads them straight after create() saw null. Re-read the row once, after the insert.
        Event::listen('eloquent.created: *', function (string $event, array $data) {
            $m = $data[0] ?? null;
            if ($m instanceof \Illuminate\Database\Eloquent\Model && $m->exists && $m->getKey() !== null) {
                try {
                    $m->refresh();
                } catch (\Throwable) {
                    // hidden by a scope or a keyless table: keep what we have
                }
            }
        });
        // Every deployment has the default Admin: after the migrations ran, make it if it is missing. (Tests create what they need themselves.)
        Event::listen(MigrationsEnded::class, function () {
            if ($this->app->runningUnitTests()) {
                return;
            }
            try {
                \App\Services\DefaultAdmin::ensure();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }
}
