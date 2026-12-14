<?php

use App\Services\Ops\BackupService;
use App\Services\Ops\HealthService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('ops:backup {--prune : also delete backups past retention}', function (BackupService $b) {
    $r = $b->create(null);
    $this->line('Backup #'.$r->id.': '.$r->status.' — '.$r->message);
    if ($this->option('prune')) {
        $this->line('Pruned '.$b->prune(null).' old backup(s).');
    }

    return $r->status === 'ok' ? 0 : 1;
})->purpose('Create an encrypted backup of the database');

Artisan::command('ops:health', function (HealthService $h) {
    $r = $h->report();
    foreach ($r['checks'] as $c) {
        $this->line(str_pad(strtoupper($c['status']), 5).str_pad($c['title'], 16).$c['detail']);
    }

    return $r['status'] === 'fail' ? 1 : 0;
})->purpose('Print the service health checks; exit code 1 when one fails');

Artisan::command('ops:restore {file : a backup id, or the file path below storage/app/private (e.g. backups/backup-….mentorbak, with its .meta.json beside it)} {--wipe : allow replacing data that is already there} {--confirm : really do it}', function (BackupService $b) {
    $arg = (string) $this->argument('file');
    $rec = ctype_digit($arg) ? \App\Models\BackupRecord::find((int) $arg) : $b->recordFromFile($arg);
    if (! $rec) {
        $this->error('Backup not found. Give a backup id, or a file path under storage/app/private that has its .meta.json beside it.');

        return 1;
    }
    $this->line('Backup '.($rec->id ? '#'.$rec->id : $rec->path).' from '.($rec->created_at ?? 'file').' ('.number_format($rec->bytes / 1048576, 2).' MB, '.count((array) $rec->manifest).' tables).');
    if (\Illuminate\Support\Facades\DB::table('users')->count() > 0 && ! $this->option('wipe')) {
        $this->error('This database already has data. Use an empty database, or add --wipe to replace it.');

        return 1;
    }
    if (! $this->option('confirm')) {
        $this->warn('Dry run: nothing changed. Add --confirm to restore.');

        return 0;
    }
    $r = $b->restoreInto($rec);
    $this->line($r['message']);

    return $r['ok'] ? 0 : 1;
})->purpose('Restore a backup into the current database (empty database, or --wipe)');

Artisan::command('ops:reconcile', function (\App\Services\Ops\ReconciliationService $r) {
    $res = $r->run();
    foreach ($res['checks'] as $c) {
        $this->line(str_pad(strtoupper($c['status']), 5).str_pad(mb_substr($c['title'], 0, 48), 50).$c['detail'].($c['examples'] ? ' ['.implode(', ', $c['examples']).']' : ''));
    }

    return $res['status'] === 'fail' ? 1 : 0;
})->purpose('Recompute derived figures from the records and compare (journal, stock, sales, receipts)');

Artisan::command('ops:golive', function (\App\Services\Ops\GoLiveService $g) {
    $st = $g->status();
    foreach ($st['automated'] as $c) {
        $this->line(str_pad(strtoupper($c['status']), 5).str_pad($c['title'], 44).$c['detail']);
    }
    $this->line('');
    $this->line($st['ready'] ? 'READY: no blockers.' : 'NOT READY:');
    foreach ($st['blockers'] as $b) {
        $this->line('  - '.$b);
    }

    return $st['ready'] ? 0 : 1;
})->purpose('Print the go-live gate: automated checks, missing sign-offs, open defects');

// A backup every night; old ones are pruned at the same time. Run `php artisan schedule:work` (or a cron line for schedule:run).
Schedule::command('ops:backup --prune')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
Schedule::call(fn () => app(\App\Services\RecipeCostingService::class)->recalc(null, 'nightly', 'Nightly check'))->name('costing-nightly')->dailyAt('04:00')->withoutOverlapping()->onOneServer();
Schedule::command('ops:reconcile')->dailyAt('03:15')->withoutOverlapping()->onOneServer();

Artisan::command('bills:generate', function (\App\Services\RecurringBillService $s) {
    $n = $s->generate();
    $this->info($n.' recurring bill'.($n === 1 ? '' : 's').' made.');
})->purpose('Make the due bills for standing payments (rent, internet, water, electricity …) that are about to fall due');

Artisan::command('bookings:messages', function (\App\Services\GuestMessageService $m) {
    $q = $m->queueReminders();
    $r = $m->process(100);
    $this->line("Reminders queued: $q. Sent {$r['sent']}, failed {$r['failed']}, waiting {$r['waiting']}.");
})->purpose('Queue due reservation reminders and send queued guest messages (email, SMS, WhatsApp)');

Artisan::command('bookings:expire-deposits', function (\App\Services\ReservationDeposits $d) {
    $this->line('Released '.$d->expireUnpaid().' reservation(s) whose deposit was not paid in time.');
})->purpose('Cancel reservations whose deposit was not received before its deadline');

Schedule::command('license:refresh')->everyFifteenMinutes()->withoutOverlapping()->onOneServer()->when(fn () => \App\Services\LicenseGate::required());
Schedule::command('update:check')->hourly()->withoutOverlapping()->onOneServer()->when(fn () => \App\Services\LicenseGate::required());
Schedule::command('alerts:till-quiet')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Artisan::command('tasks:generate {--date= : YYYY-MM-DD, default today}', function (\App\Services\TaskService $t) {
    $d = $this->option('date') ?: now()->toDateString();
    $r = $t->generate($d);
    $late = $t->escalateOverdue();
    $this->line("Tasks for $d: {$r['created']} made, {$r['nobody']} template(s) found nobody on the rota; $late overdue reported.");
})->purpose('Make the day\'s tasks from the templates for whoever is on the published rota, and tell managers about overdue work');
Schedule::command('tasks:generate')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('bills:generate')->dailyAt('05:00')->withoutOverlapping()->onOneServer();
Schedule::command('bookings:messages')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('bookings:expire-deposits')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

Artisan::command('demo:sales {--days=45 : how many days back} {--site=* : site codes (default: every active site, or two demo sites when none exist)} {--fresh : remove earlier demo data first}', function (\App\Services\Reports\DemoSalesService $d) {
    if (app()->environment('production') && ! $this->option('fresh') && \App\Models\Site::where('is_active', true)->exists()) {
        if (! $this->confirm('This is production. Add demo sales to the real sites?', false)) {
            return 1;
        }
    }
    if ($this->option('fresh')) {
        $this->info('Removed '.$d->wipe().' demo rows.');
    }
    $days = max(1, min(180, (int) $this->option('days')));
    foreach ($d->sites($this->option('site') ?: null) as $i => $site) {
        $n = $d->run($site, $i + 1, $days);
        $this->info("{$site->code}: {$n['orders']} orders, {$n['voids']} voids, {$n['refunds']} refunds, {$n['shifts']} closed shifts over $days days.");
    }
    $this->line('Open Sales → Reports & analytics to see them. Remove it with: php artisan demo:clear');
})->purpose('Load demo trading history so the reports have something to show');

Artisan::command('demo:clear', function (\App\Services\Reports\DemoSalesService $d) {
    $this->info('Removed '.$d->wipe().' demo rows.');
})->purpose('Remove the demo trading history');
Schedule::command('health:report')->hourly()->withoutOverlapping()->onOneServer()->when(fn () => \App\Services\LicenseGate::required());
Schedule::command('support:sweep')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

Artisan::command('hr:compliance-notify', function (\App\Services\ComplianceService $c) {
    $this->line('Sent '.$c->run().' notice(s).');
})->purpose('Warn about staff health certificates and tests that are about to expire or have expired');

Schedule::command('hr:compliance-notify')->dailyAt('07:30');

Artisan::command('tickets:release', function (\App\Services\TicketingService $t) {
    $this->line('Released '.$t->releaseExpired().' unpaid online order(s).');
})->purpose('Give back the tickets held by online orders that were not paid in time');

Schedule::command('tickets:release')->everyMinute()->withoutOverlapping()->onOneServer();

Artisan::command('demo:seed', function () {
    $this->call('db:seed', ['--class' => \Database\Seeders\DemoDataSeeder::class, '--force' => true]);
})->purpose('Load a full set of historical demo data: two sites, sales, inventory, purchasing, HR, finance, CRM, banqueting');

Artisan::command('demo:deep {--force : load every section again}', function () {
    (new \Database\Seeders\Deep\DeepDemoSeeder)->setCommand($this)->run((bool) $this->option('force'));
})->purpose('Load the deep demo layer: recipes, production, stock movements, sales and till activity, finance and fixed assets, HR and CRM');

Artisan::command('demo:coverage {--empty : only tables with no rows}', function () {
    $rows = \Database\Seeders\Deep\DeepDemoSeeder::coverage();
    $empty = array_filter($rows, fn ($r) => $r['rows'] === 0);
    $this->table(['Table', 'Rows'], array_map(fn ($r) => [$r['table'], $r['rows']], $this->option('empty') ? $empty : $rows));
    $this->info(count($rows) - count($empty).' of '.count($rows).' tables have data; '.count($empty).' are empty.');
})->purpose('List every table and how many rows demo data (or real use) put in it');

// Customer invoicing: issue recurring invoices that have come due, then remind customers of overdue ones.
Artisan::command('ar:run', function (\App\Services\ArService $s) {
    $u = \App\Models\User::where('is_active', true)->where('bo_access', true)->get()->first(fn ($x) => $x->allows('accounts.manage'));
    if (! $u) {
        $this->warn('No user who may manage accounts.');

        return 1;
    }
    $a = $s->runRecurring($u);
    $b = $s->sendReminders();
    $lim = app(\App\Services\CreditLimitService::class)->expire();
    $this->info("Recurring: {$a['made']} issued, {$a['waiting']} waiting for approval. Reminders: {$b['sent']} sent, {$b['no_email']} not emailed. Temporary credit limits restored: {$lim}.");

    return 0;
})->purpose('Issue due recurring customer invoices and send overdue reminders');
Schedule::command('ar:run')->dailyAt('06:00')->withoutOverlapping()->onOneServer();

// Internal controls: look for suspicious activity every night (each finding is raised once).
Schedule::call(fn () => app(\App\Services\ControlService::class)->scan(now()->subDays(2)->toDateString(), now()->toDateString()))->name('control-scan')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

// Move input VAT on older supplier invoices out of price differences into the input VAT account (safe to run again).
// Finance follows the operation by itself: sales, stock, cash and bank entries, invoices, payroll, events and gift cards are posted to the books every minute.
// Turn it off with the setting auto_post_books = 0 if a team prefers to post by hand from Accounting.
Schedule::call(function () {
    if (! (bool) \App\Models\Setting::get('auto_post_books', true)) {
        return;
    }
    $by = \App\Models\User::where('role', 'owner')->where('is_active', true)->orderBy('id')->first();
    if (! $by) {
        return;
    }
    $res = app(\App\Services\PostingService::class)->sync($by);
    \App\Models\Setting::put('gl_last_auto_post', now()->toDateTimeString());
    \App\Models\Setting::put('gl_last_auto_post_errors', count($res['errors'] ?? []));
})->name('books-auto-post')->everyMinute()->withoutOverlapping()->onOneServer();

Artisan::command('ledger:vat-reclass', function (\App\Services\PostingService $p) {
    $this->info($p->reclassInputVat().' invoice(s) corrected.');
})->purpose('Post input VAT on supplier invoices approved before VAT had its own account');

// Loyalty: queued guest messages and webhooks go out every minute; held money is released when it expires; allowances are issued when a new period starts.
Schedule::call(function () {
    app(\App\Services\Messaging\Messenger::class)->dispatchDue();
    app(\App\Services\Messaging\WebhookService::class)->deliverDue();
    app(\App\Services\WalletService::class)->expireHolds();
})->name('loyalty-queues')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::call(fn () => app(\App\Services\WalletService::class)->issueAllowances())->name('wallet-allowances')->hourly()->withoutOverlapping()->onOneServer();

Artisan::command('quickmenu:auto', function (\App\Services\QuickMenuAuto $a) {
    $this->line('Wrote '.$a->run().' automatic quick menu tab(s) (draft: publish to send them to the tills).');
})->purpose('Rebuild the Best sellers and Top earners quick menu tabs from last month\'s sales');
Schedule::command('quickmenu:auto')->weeklyOn(1, '03:00')->withoutOverlapping()->onOneServer()->when(fn () => \App\Services\QuickMenuAuto::enabled());

Artisan::command('packages:auto', fn (\App\Services\AutoPublisher $a) => $this->line($a->run() ? 'Published a new version.' : 'Nothing to send, or it cannot be sent yet.'))->purpose('Make Back Office changes live on the tills now');
Schedule::command('packages:auto')->everyMinute()->withoutOverlapping()->onOneServer()->when(fn () => \App\Services\AutoPublisher::enabled());

Artisan::command('stock:starter {--site= : only this site code}', function () {
    $owner = \App\Models\User::where('role', 'owner')->orderBy('id')->first();
    if (! $owner) {
        $this->error('There is no owner yet.');

        return 1;
    }
    $seed = app(\Database\Seeders\StarterInventorySeeder::class);
    $seed->master($owner);
    $sites = \App\Models\Site::where('is_active', true)->when($this->option('site'), fn ($q, $c) => $q->where('code', $c))->get();
    foreach ($sites as $site) {
        $seed->stockSite($owner, $site);
        $this->line("Stock booked for {$site->code} (skipped if it already had it).");
    }
    $sites->isEmpty() && $this->warn('No site yet: the stock items and recipes are made; run this again once a till has connected.');
    foreach ($seed->failures as $f) {
        $this->warn($f);
    }
})->purpose('Book starter stock, production and recipes for the starter menu so sales visibly take stock out (demo and testing)');

Artisan::command('items:assign-places', function (\App\Services\PlaceBackfill $b) {
    $r = $b->run();
    $this->info("Places set up or typed: {$r['places']}; items given a place: {$r['items']}; modifier groups given a place or 'with the main item': {$r['groups']}.");
    $this->line('Check the result in Config > Items and Modifier groups: it is a guess from each item\'s course.');
})->purpose('Give every item and modifier group a production place (needed once, for a Back Office set up before places were compulsory)');

Artisan::command('loyalty:periodic', function (\App\Services\LoyaltyPeriodic $p) {
    $r = $p->run();
    $this->line("Scheduled campaign actions: {$r['done']} done, {$r['failed']} failed, {$r['skipped']} skipped.");

    return $r['failed'] ? 1 : 0;
})->purpose('Run campaign actions that are on a schedule: wallet top-ups and points zero-out');
Schedule::command('loyalty:periodic')->hourly()->withoutOverlapping()->onOneServer();

Artisan::command('loyalty:accrue', function (\App\Services\LoyaltyService $l) {
    $r = $l->accrue();
    $this->line("Points posted from sales: {$r['posted']}, skipped: {$r['skipped']}.");
})->purpose('Credit loyalty points for every sale that belongs to a member, and correct points when a sale changes');
Schedule::command('loyalty:accrue')->everyTenMinutes()->withoutOverlapping()->onOneServer();

Artisan::command('loyalty:birthdays', function (\App\Services\BirthdayReminders $b) {
    $this->line('Birthday lists sent: '.$b->runDue());
})->purpose('Email each store its upcoming guest birthdays when it is due');
Schedule::command('loyalty:birthdays')->dailyAt('06:30')->withoutOverlapping()->onOneServer();

Artisan::command('sms:check-balance', function (\App\Services\SmsBalanceMonitor $m) {
    $this->line('SMS balance check: '.$m->check());
})->purpose('Email the alert address when the SMS credit is low');
Schedule::command('sms:check-balance')->hourly()->withoutOverlapping()->onOneServer();

// Weather for each site (Open-Meteo) and the daily saved forecast, so forecast can be compared with actual and learned from.
Artisan::command('weather:fetch', function (\App\Services\WeatherService $w) {
    foreach ($w->fetchAll() as $id => $r) {
        $this->line('Site '.$id.': '.($r['ok'] ? $r['days'].' days stored' : 'skipped — '.$r['error']));
    }
})->purpose('Fetch the weather for every active site from Open-Meteo');

Artisan::command('forecast:snapshot {--days=14 : how many coming days to save} {--no-backfill : do not back-test sites with no saved forecasts}', function (\App\Services\ForecastTracker $t) {
    if (! $this->option('no-backfill')) {
        foreach ($t->backfillNew() as $id => $n) {
            $this->line('Site '.$id.': back-tested '.$n.' past days');
        }
    }
    foreach (\App\Models\Site::where('is_active', true)->get() as $s) {
        $this->line('Site '.$s->id.': saved '.$t->snapshot($s, max(1, min(28, (int) $this->option('days')))).' days');
    }
    \App\Models\ForecastSnapshot::whereDate('day', '<', now()->subDays(150)->toDateString())->delete();
})->purpose('Save today\'s forecast for the coming days (and back-test sites that have none yet)');

Artisan::command('forecast:backtest {--weeks=8} {--site= : one site id}', function (\App\Services\ForecastTracker $t) {
    $sites = \App\Models\Site::where('is_active', true)->when($this->option('site'), fn ($q, $id) => $q->whereKey($id))->get();
    foreach ($sites as $s) {
        $this->line($s->name.': replayed '.$t->backtest($s, max(2, min(26, (int) $this->option('weeks')))).' days');
    }
})->purpose('Replay the last weeks, forecasting each day from what was known before it, so there is a record to learn from');

Schedule::command('weather:fetch')->everyThreeHours()->withoutOverlapping()->onOneServer()->when(fn () => \App\Services\WeatherService::enabled());
Schedule::command('forecast:snapshot')->dailyAt('05:20')->withoutOverlapping()->onOneServer();
