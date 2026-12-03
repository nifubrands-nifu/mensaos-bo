<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\Site;
use App\Models\Storage;
use App\Models\ToleranceAck;
use App\Models\ToleranceRule;
use App\Services\ToleranceService;
use Illuminate\Http\Request;

/** How much stock loss is allowed, and who has been told. */
class ToleranceController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->get();

        return view('tolerance.index', ['rules' => ToleranceRule::whereIn('site_id', $sites->pluck('id'))->orderByDesc('is_active')->orderBy('name')->get(), 'sites' => $sites, 'siteNames' => Site::pluck('name', 'id'),
            'storages' => Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'storageNames' => Storage::pluck('name', 'id'), 'bases' => ToleranceService::BASES,
            'acks' => ToleranceAck::get()->groupBy('tolerance_rule_id'), 'names' => Employee::pluck('display_name', 'id'), 'employees' => Employee::whereIn('status', ['active', 'suspended'])->orderBy('display_name')->get(['id', 'display_name'])]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            app(ToleranceService::class)->save($r->user(), $r->filled('rule_id') ? ToleranceRule::findOrFail((int) $r->input('rule_id')) : null, $r->all());

            return back()->with('ok', 'Rule saved.');
        });
    }

    public function toggle(Request $r, ToleranceRule $rule)
    {
        return $this->guard(function () use ($r, $rule) {
            app(ToleranceService::class)->save($r->user(), $rule, ['name' => $rule->name, 'scope' => $rule->scope, 'storage_id' => $rule->storage_id, 'basis' => $rule->basis, 'allowed' => $rule->allowed, 'amber_multiple' => $rule->amber_multiple, 'effective_from' => $rule->effective_from->toDateString(), 'is_active' => ! $rule->is_active]);

            return back()->with('ok', 'Updated.');
        });
    }

    public function ack(Request $r, ToleranceRule $rule)
    {
        return $this->guard(function () use ($r, $rule) {
            foreach ((array) $r->input('employee_ids', []) as $id) {
                app(ToleranceService::class)->acknowledge($r->user(), $rule, (int) $id);
            }

            return back()->with('ok', 'Recorded.');
        });
    }
}
