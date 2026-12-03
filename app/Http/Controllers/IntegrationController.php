<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Integration;
use App\Models\IntegrationEvent;
use App\Models\IntegrationSecret;
use App\Models\Site;
use App\Services\Ops\IntegrationCatalog;
use App\Services\Ops\IntegrationService;
use Illuminate\Http\Request;

/** Integration catalog and plugin lifecycle. The rules live in IntegrationService; credentials are write-only here. */
class IntegrationController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly IntegrationService $svc) {}

    private function done(string $message, callable $fn, ?string $to = null)
    {
        return $this->guard(function () use ($message, $fn, $to) {
            $r = $fn();

            return ($to ? redirect($to) : back())->with('ok', $message);
        });
    }

    public function index(Request $r)
    {
        return view('integrations.index', [
            'rows' => Integration::orderBy('name')->get(), 'catalog' => IntegrationCatalog::all(), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(),
            'svc' => $this->svc, 'can' => $r->user()->allows('integrations.manage'), 'envs' => IntegrationService::ENVS,
        ]);
    }

    public function show(Request $r, Integration $integration)
    {
        $events = IntegrationEvent::where('integration_id', $integration->id)->orderByDesc('id')->limit(100)->get();
        $u = $r->user();

        return view('integrations.show', [
            'i' => $integration, 'cat' => IntegrationCatalog::get($integration->adapter), 'events' => $events, 'svc' => $this->svc,
            'secrets' => IntegrationSecret::where('integration_id', $integration->id)->orderBy('name')->orderByDesc('version')->get(),
            'can' => $u->allows('integrations.manage'), 'canSecrets' => $u->allows('integrations.secrets'), 'canEnable' => $u->allows('integrations.enable'), 'envs' => IntegrationService::ENVS,
        ]);
    }

    public function register(Request $r)
    {
        return $this->guard(function () use ($r) {
            $in = $r->validate(['adapter' => ['required', 'string', 'max:40'], 'code' => ['required', 'string', 'max:40'], 'name' => ['required', 'string', 'max:80'], 'environment' => ['required', 'string', 'max:12'], 'site_id' => ['nullable', 'integer']]);
            $i = $this->svc->register($r->user(), $in['adapter'], $in['code'], $in['name'], $in['environment'], $in['site_id'] ?? null);

            return redirect()->route('integrations.show', $i)->with('ok', 'Registered. Add its settings and credentials, then test it.');
        });
    }

    public function configure(Request $r, Integration $integration)
    {
        return $this->done('Settings saved.', function () use ($r, $integration) {
            $r->validate(['timeout_seconds' => ['required', 'integer'], 'max_retries' => ['required', 'integer']]);
            $this->svc->configure($r->user(), $integration, (array) $r->input('settings', []), (int) $r->input('timeout_seconds'), (int) $r->input('max_retries'));
        });
    }

    public function secret(Request $r, Integration $integration)
    {
        return $this->done('Credential saved. The previous version was retired.', function () use ($r, $integration) {
            $in = $r->validate(['name' => ['required', 'string', 'max:40'], 'value' => ['required', 'string', 'max:500']]);
            $this->svc->setSecret($r->user(), $integration, $in['name'], $in['value']);
        });
    }

    public function test(Request $r, Integration $integration)
    {
        return $this->guard(function () use ($r, $integration) {
            $i = $this->svc->test($r->user(), $integration);

            return back()->with($i->last_test_ok ? 'ok' : 'warn', ($i->last_test_ok ? 'Test passed: ' : 'Test failed: ').$i->last_test_message);
        });
    }

    public function enable(Request $r, Integration $integration)
    {
        return $this->done('Switched on.', fn () => $this->svc->enable($r->user(), $integration));
    }

    public function disable(Request $r, Integration $integration)
    {
        return $this->done('Switched off. Its history is kept.', fn () => $this->svc->disable($r->user(), $integration, (string) $r->input('reason')));
    }

    public function environment(Request $r, Integration $integration)
    {
        return $this->done('Environment changed. Test it again before switching it on.', fn () => $this->svc->setEnvironment($r->user(), $integration, (string) $r->input('environment'), (string) $r->input('reason')));
    }

    public function uninstall(Request $r, Integration $integration)
    {
        return $this->done('Uninstalled. Credentials were erased; the history is kept.', fn () => $this->svc->uninstall($r->user(), $integration, (string) $r->input('reason')));
    }

    public function retry(Request $r, IntegrationEvent $event)
    {
        return $this->done('Retried.', fn () => $this->svc->retry($r->user(), $event));
    }

    public function reconcile(Request $r, IntegrationEvent $event)
    {
        return $this->done('Reconciled.', fn () => $this->svc->reconcile($r->user(), $event, (string) $r->input('outcome'), $r->input('ref'), (string) $r->input('reason')));
    }
}
