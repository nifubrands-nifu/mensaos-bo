<?php

namespace App\Services\Ops;

use App\Models\BackupRecord;
use App\Models\GoliveDefect;
use App\Models\GoliveSignoff;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * The go-live gate. Automated checks (configuration, recovery, data, integrations), named sign-offs for what only a person can vouch for,
 * and a defect register. Approval needs: no failed automated check, every sign-off given by at least two different people,
 * no open P0 defect, and every open P1 accepted by name. Approval can be withdrawn; it is audited both ways.
 */
class GoLiveService
{
    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $code, string $msg, int $status = 409): never
    {
        throw new ApiError($msg, $code, $status);
    }

    /** @return array<string, array{0: string, 1: string}> key => [title, hint] with the group name */
    public static function items(): array
    {
        $out = [];
        foreach ((array) config('backoffice.golive') as $group => $items) {
            foreach ($items as $k => $v) {
                $out[$k] = ['group' => $group, 'title' => $v[0], 'hint' => $v[1]];
            }
        }

        return $out;
    }

    /** @return list<array{key: string, title: string, status: string, detail: string}> status pass | warn | fail */
    public function automated(): array
    {
        $c = [];
        $add = function (string $key, string $title, string $status, string $detail) use (&$c) {
            $c[] = ['key' => $key, 'title' => $title, 'status' => $status, 'detail' => $detail];
        };
        $add('env', 'Production environment', app()->environment('production') ? 'pass' : 'fail', 'The system is running in "'.app()->environment().'" mode; it must be "production" for a live site.');
        $add('debug', 'Debug mode off', config('app.debug') ? 'fail' : 'pass', config('app.debug') ? 'Debug mode is on: error pages would show internals. Ask your administrator to turn it off.' : 'Debug mode is off.');
        $add('key', 'Application key set', config('app.key') ? 'pass' : 'fail', config('app.key') ? 'Set (keep a copy apart from backups).' : 'The application key is empty. Ask your administrator to set it.');
        $add('https', 'Served over https', str_starts_with((string) config('app.url'), 'https://') ? 'pass' : 'fail', 'The site address is '.config('app.url').'.');
        $add('cookie_secure', 'Session cookie is secure', config('session.secure') ? 'pass' : 'fail', config('session.secure') ? 'SESSION_SECURE_COOKIE is on.' : 'Set SESSION_SECURE_COOKIE=true.');
        $add('cookie_http_only', 'Session cookie not readable by scripts', config('session.http_only') ? 'pass' : 'fail', 'SESSION_HTTP_ONLY is '.(config('session.http_only') ? 'on' : 'off').'.');
        $add('session_encrypt', 'Session contents encrypted', config('session.encrypt') ? 'pass' : 'warn', config('session.encrypt') ? 'On.' : 'SESSION_ENCRYPT=true is recommended.');
        $add('queue', 'A real queue driver', config('queue.default') === 'sync' ? 'warn' : 'pass', 'QUEUE_CONNECTION is '.config('queue.default').'.');
        $add('database', 'A production database', DB::getDriverName() === 'sqlite' ? 'warn' : 'pass', 'Driver: '.DB::getDriverName().($c && DB::getDriverName() === 'sqlite' ? ' (fine for a single site, not for several)' : '').'.');
        $add('approvals', 'Second-approver policy on', Setting::get('require_second_approver') ? 'pass' : 'fail', Setting::get('require_second_approver') ? 'On.' : 'Settings → approval policy is off.');
        $owners = User::where('role', 'owner')->where('is_active', true)->count();
        $add('owners', 'At least two active owners', $owners >= 2 ? 'pass' : 'fail', $owners.' active owner(s). Two are needed so one can approve the other and nobody is locked out.');
        $demo = User::where('is_active', true)->where(fn ($q) => $q->where('email', 'like', '%@example.com')->orWhere('email', 'like', '%@example.org')->orWhere('email', 'like', '%.test'))->count();
        $add('demo_users', 'No demo accounts', $demo ? 'fail' : 'pass', $demo ? $demo.' active account(s) use an example address. Remove or change them.' : 'None found.');

        $pending = collect(glob(database_path('migrations/*.php')))->map(fn ($f) => basename($f, '.php'))->diff(DB::table('migrations')->pluck('migration'))->count();
        $add('migrations', 'All migrations have run', $pending ? 'fail' : 'pass', $pending ? $pending.' pending.' : 'Up to date.');

        $good = BackupRecord::where('status', 'ok')->whereNull('pruned_at')->orderByDesc('id')->first();
        $rpo = (int) config('backoffice.ops.backup_rpo_hours');
        $add('backup_fresh', 'A recent good backup', $good && $good->created_at->diffInHours(now()) <= $rpo ? 'pass' : 'fail', $good ? 'Newest is '.$good->created_at->diffInHours(now()).' hour(s) old (target '.$rpo.').' : 'No backup exists.');
        $drill = BackupRecord::where('verified_ok', true)->where('verified_how', 'restore')->orderByDesc('verified_at')->first();
        $add('restore_tested', 'Restore proven', $drill && $drill->verified_at->gte(now()->subDays((int) config('backoffice.ops.restore_drill_days'))) ? 'pass' : 'fail', $drill ? 'Last restore test '.$drill->verified_at->format('Y-m-d').'.' : 'No restore test has passed.');
        $add('offsite', 'Off-site backup copy', config('backoffice.ops.backup_offsite_disk') && $good && $good->offsite_ok ? 'pass' : 'fail', config('backoffice.ops.backup_offsite_disk') ? 'Disk "'.config('backoffice.ops.backup_offsite_disk').'".' : 'BACKUP_OFFSITE_DISK is not set.');

        $last = Setting::get('reconcile_last');
        $fresh = is_array($last) && ! empty($last['at']) && \Illuminate\Support\Carbon::parse($last['at'])->gte(now()->subHours(48));
        $add('reconcile', 'Data checks pass', $fresh && ($last['status'] ?? '') !== 'fail' ? (($last['status'] ?? '') === 'warn' ? 'warn' : 'pass') : 'fail', $fresh ? 'Last run: '.$last['status'].'.' : 'Not run in the last 48 hours.');

        $unknown = IntegrationEvent::where('status', 'unknown')->count();
        $untested = Integration::where('status', 'enabled')->get()->filter(fn ($i) => app(IntegrationService::class)->needsRetest($i))->count();
        $add('integrations', 'Integrations are clean', $unknown || $untested ? 'fail' : 'pass', $unknown || $untested ? $unknown.' unknown call(s), '.$untested.' changed since test.' : 'No unknown calls; all enabled integrations match their last test.');
        $sandbox = Integration::where('status', 'enabled')->where('environment', 'sandbox')->count();
        $add('sandbox', 'No sandbox integration is live', $sandbox ? 'warn' : 'pass', $sandbox ? $sandbox.' enabled integration(s) still use the sandbox.' : 'All enabled integrations use production.');

        return $c;
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $auto = $this->automated();
        $signs = GoliveSignoff::all()->keyBy('item_key');
        $items = self::items();
        $open = GoliveDefect::where('status', 'open')->get();
        $blockers = [];
        foreach ($auto as $a) {
            $a['status'] === 'fail' && $blockers[] = $a['title'];
        }
        $missing = array_values(array_diff(array_keys($items), $signs->keys()->all()));
        foreach ($missing as $k) {
            $blockers[] = 'Sign-off: '.$items[$k]['title'];
        }
        $signers = $signs->pluck('signed_by')->filter()->unique()->count();
        if (count($missing) === 0 && $signers < 2) {
            $blockers[] = 'Sign-offs must come from at least two different people';
        }
        foreach ($open->where('severity', 'P0') as $d) {
            $blockers[] = 'Open P0 defect: '.$d->title;
        }
        foreach ($open->where('severity', 'P1') as $d) {
            $blockers[] = 'P1 defect not resolved or accepted: '.$d->title;
        }

        return ['automated' => $auto, 'items' => $items, 'signoffs' => $signs, 'defects' => GoliveDefect::orderByRaw("case status when 'open' then 0 else 1 end")->orderBy('severity')->orderByDesc('id')->limit(100)->get(),
            'blockers' => $blockers, 'ready' => $blockers === [], 'approval' => Setting::get('golive_approval')];
    }

    public function sign(User $by, string $key, string $note): GoliveSignoff
    {
        $this->need($by, 'ops.manage');
        if (! isset(self::items()[$key])) {
            $this->fail('BAD_ITEM', 'That checklist item does not exist.', 422);
        }
        $note = trim($note);
        if (mb_strlen($note) < 8) {
            $this->fail('NOTE_REQUIRED', 'Say what was checked, in at least a sentence.', 422);
        }
        if (Setting::get('golive_approval')) {
            $this->fail('ALREADY_APPROVED', 'Go-live was approved. Withdraw the approval before changing sign-offs.');
        }
        $s = GoliveSignoff::updateOrCreate(['item_key' => $key], ['signed_by' => $by->id, 'note' => mb_substr($note, 0, 255), 'signed_at' => now()]);
        Audit::record('golive.signed', 'golive', $key, null, ['by' => $by->id], mb_substr($note, 0, 255));

        return $s;
    }

    public function unsign(User $by, string $key, string $reason): void
    {
        $this->need($by, 'ops.manage');
        if (Setting::get('golive_approval')) {
            $this->fail('ALREADY_APPROVED', 'Go-live was approved. Withdraw the approval first.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('REASON_REQUIRED', 'Say why.', 422);
        }
        GoliveSignoff::where('item_key', $key)->delete();
        Audit::record('golive.unsigned', 'golive', $key, null, null, mb_substr($reason, 0, 255));
    }

    public function reportDefect(User $by, string $title, string $severity, ?string $detail): GoliveDefect
    {
        $this->need($by, 'ops.manage');
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 160 || ! in_array($severity, ['P0', 'P1', 'P2', 'P3'], true)) {
            $this->fail('BAD_VALUE', 'Give a title and a severity P0 to P3.', 422);
        }
        $d = GoliveDefect::create(['title' => $title, 'severity' => $severity, 'detail' => $detail ? mb_substr($detail, 0, 2000) : null, 'reported_by' => $by->id]);
        Audit::record('golive.defect', 'defect', $d->id, null, ['severity' => $severity], $title);
        if (Setting::get('golive_approval') && in_array($severity, ['P0', 'P1'], true)) {
            Setting::put('golive_approval', null);                       // a new blocker withdraws the approval
            Audit::record('golive.withdrawn', 'golive', null, null, null, 'New '.$severity.' defect: '.$title);
        }

        return $d;
    }

    /** resolve = fixed; accept = known and accepted by name (P1 only, never P0). */
    public function closeDefect(User $by, GoliveDefect $d, string $how, string $resolution): GoliveDefect
    {
        $this->need($by, 'ops.manage');
        if ($d->status !== 'open') {
            $this->fail('NOT_OPEN', 'That defect is already closed.');
        }
        if (! in_array($how, ['resolved', 'accepted'], true)) {
            $this->fail('BAD_VALUE', 'Choose resolved or accepted.', 422);
        }
        if ($how === 'accepted' && $d->severity === 'P0') {
            $this->fail('P0_CANNOT_BE_ACCEPTED', 'A P0 defect must be fixed. It cannot be accepted.', 422);
        }
        $resolution = trim($resolution);
        if (mb_strlen($resolution) < 8) {
            $this->fail('NOTE_REQUIRED', 'Say what was done, or why it is accepted.', 422);
        }
        if ($how === 'accepted' && (int) $d->reported_by === $by->id) {
            $this->fail('SELF_APPROVAL', 'Someone other than the person who reported it must accept it.', 403);
        }
        $d->update(['status' => $how, 'resolution' => mb_substr($resolution, 0, 255), 'closed_by' => $by->id, 'closed_at' => now()]);
        Audit::record('golive.defect_closed', 'defect', $d->id, null, ['how' => $how], mb_substr($resolution, 0, 255));

        return $d;
    }

    public function approve(User $by): array
    {
        $this->need($by, 'ops.manage');
        $st = $this->status();
        if (! $st['ready']) {
            $this->fail('NOT_READY', 'Not ready: '.implode('; ', array_slice($st['blockers'], 0, 5)).(count($st['blockers']) > 5 ? '…' : '').'.');
        }
        $a = ['at' => now()->toIso8601String(), 'by' => $by->id, 'name' => $by->name, 'release' => config('backoffice.ops.version')];
        Setting::put('golive_approval', $a);
        Audit::record('golive.approved', 'golive', null, null, $a);

        return $a;
    }

    public function withdraw(User $by, string $reason): void
    {
        $this->need($by, 'ops.manage');
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('REASON_REQUIRED', 'Say why.', 422);
        }
        Setting::put('golive_approval', null);
        Audit::record('golive.withdrawn', 'golive', null, null, null, mb_substr($reason, 0, 255));
    }
}
