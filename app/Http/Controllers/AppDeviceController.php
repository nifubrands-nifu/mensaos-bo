<?php

namespace App\Http\Controllers;

use App\Models\AppDevice;
use App\Services\AppDevices;
use App\Services\Audit;
use App\Support\ApiError;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;

/** Phone apps page: where each app lives, and the devices set up to use it (Access control managers add and remove them). */
class AppDeviceController extends Controller
{
    public function index(Request $r): View
    {
        $manage = $r->user()->allows('access.manage');
        $devices = $manage ? AppDevice::whereNull('revoked_at')->orderBy('app')->orderBy('id')->get()->groupBy('app') : collect();
        $usage = [];
        foreach (AppDevices::APPS as $app => $label) {
            $usage[$app] = ['used' => AppDevices::used($app), 'limit' => AppDevices::limit($app)];
        }

        return view('apps', ['manage' => $manage, 'devices' => $devices, 'usage' => $usage, 'required' => AppDevices::required(), 'labels' => AppDevices::APPS]);
    }

    public function store(Request $r): RedirectResponse
    {
        $in = $r->validate(['app' => ['required', 'in:'.implode(',', array_keys(AppDevices::APPS))], 'name' => ['nullable', 'string', 'max:80']]);
        try {
            $out = AppDevices::add($in['app'], (string) ($in['name'] ?? ''), $r->user()->id);
        } catch (ApiError $e) {
            return redirect()->route('apps')->withErrors(['device' => $e->getMessage()]);
        }
        Audit::record('app_device.added', 'app_device', $out['device']->id, null, ['app' => $in['app'], 'name' => $out['device']->name]);

        return redirect()->route('apps')->with('device_code', ['app' => $in['app'], 'name' => $out['device']->name, 'code' => $out['code'], 'hours' => (int) config('backoffice.app_device_code_hours', 48)]);
    }

    public function destroy(AppDevice $device): RedirectResponse
    {
        AppDevices::revoke($device);
        Audit::record('app_device.removed', 'app_device', $device->id, null, ['app' => $device->app, 'name' => $device->name]);

        return redirect()->route('apps')->with('ok', 'Device removed. It is signed out and its place is free.');
    }
}
