<?php

namespace App\Http\Controllers;

use App\Models\ConfigPackage;
use App\Models\Site;
use App\Services\PackageService;
use App\Support\ApiError;
use Illuminate\Http\Request;

class PackageController extends Controller
{
    public function __construct(private readonly PackageService $packages) {}

    public function index(Request $r)
    {
        $live = ConfigPackage::latestPublished(true);

        return view('packages.index', ['packages' => ConfigPackage::lite()->where('status', '!=', 'discarded')->orderByDesc('version')->limit(60)->get(), 'live' => $live,
            'sites' => Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(),
            'acks' => $live ? $live->acks()->get()->groupBy('site_id') : collect()]);
    }

    public function show(ConfigPackage $package)
    {
        $prev = ConfigPackage::where('version', '<', $package->version)->whereIn('status', ['published', 'superseded'])->orderByDesc('version')->first();

        return view('packages.show', ['package' => $package, 'diff' => $this->packages->diff($package, $prev), 'prev' => $prev,
            'acks' => $package->acks()->get()->groupBy('site_id'), 'sites' => Site::orderBy('name')->get()->keyBy('id'), 'counts' => collect($package->payload['entities'] ?? [])->map(fn ($e) => is_countable($e) ? count($e) : 0)]);
    }

    public function store(Request $r)
    {
        return $this->run(fn () => $this->packages->build($r->user(), $r->input('notes')), 'Package prepared. A second person can now approve it.', fn ($p) => redirect()->route('packages.show', $p));
    }

    public function approve(Request $r, ConfigPackage $package)
    {
        return $this->run(fn () => $this->packages->approve($r->user(), $package), 'Approved. It can be published now.');
    }

    public function publish(Request $r, ConfigPackage $package)
    {
        return $this->run(fn () => $this->packages->publish($r->user(), $package), 'Published. Each POS picks it up on its next sync.');
    }

    public function rollback(Request $r, ConfigPackage $package)
    {
        return $this->run(fn () => $this->packages->rollback($r->user(), $package, $r->input('reason')), 'Rolled back as a new version. Past sales are untouched.', fn ($p) => redirect()->route('packages.show', $p));
    }

    public function discard(Request $r, ConfigPackage $package)
    {
        return $this->run(function () use ($r, $package) {
            $this->packages->discard($r->user(), $package);

            return $package;
        }, 'Discarded.', fn () => redirect()->route('packages.index'));
    }

    private function run(\Closure $do, string $ok, ?\Closure $to = null)
    {
        try {
            $res = $do();
        } catch (ApiError $e) {
            return back()->withErrors(['form' => $e->getMessage()]);
        }

        return ($to ? $to($res) : back())->with('ok', $ok);
    }
}
