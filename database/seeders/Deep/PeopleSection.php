<?php

namespace Database\Seeders\Deep;

use App\Services\Audit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * People and the rest: leave (requests, events, ledger), rota, attendance with corrections, staff charges, tasks and inspections, SOPs,
 * employee documents, customer addresses/contacts/requests, saved reports, document templates, till role templates and personal
 * overrides, audit entries and backup records. Rows go in through the shared helper, which skips columns this version does not have.
 */
final class PeopleSection implements Section
{
    public static function key(): string
    {
        return 'people';
    }

    public static function run(Ctx $c): void
    {
        $owner = $c->owner();
        $site = $c->site();
        $emps = DB::table('employees')->orderBy('id')->limit(8)->pluck('id')->all();

        $c->step('leave', function () use ($c, $owner, $emps) {
            $types = DB::table('leave_types')->orderBy('id')->pluck('id')->all();
            if (! $emps || ! $types || DB::table('leave_requests')->exists()) {
                return;
            }
            $n = 0;
            foreach (array_slice($emps, 0, 6) as $i => $e) {
                $t = $types[$i % count($types)];
                $c->ins('leave_ledger', ['employee_id' => $e, 'leave_type_id' => $t, 'days' => 21, 'kind' => 'accrual', 'period_key' => date('Y').'-grant', 'effective_on' => date('Y').'-01-01', 'reason' => 'Annual entitlement', 'user_id' => $owner]);
                foreach ([['approved', 70, 5], ['approved', 30, 2], [['requested', 'rejected', 'cancelled'][$i % 3], 8, 3]] as [$st, $ago, $len]) {
                    $s = Carbon::now()->subDays($ago + $i);
                    $id = $c->ins('leave_requests', ['number' => 'LV-D'.str_pad((string) (++$n), 4, '0', STR_PAD_LEFT), 'employee_id' => $e, 'leave_type_id' => $t, 'starts_on' => $s->toDateString(), 'ends_on' => $s->copy()->addDays($len - 1)->toDateString(), 'days' => $len, 'note' => 'Family matters', 'status' => $st, 'status_reason' => $st === 'rejected' ? 'Peak weekend, not enough cover' : null, 'requested_by' => $owner, 'decided_by' => $st === 'requested' ? null : $owner, 'decided_at' => $st === 'requested' ? null : $s->copy()->subDays(5)->toDateTimeString(), 'created_at' => $s->copy()->subDays(9)->toDateTimeString()]);
                    $c->ins('leave_events', ['leave_request_id' => $id, 'user_id' => $owner, 'kind' => 'requested', 'note' => null, 'created_at' => $s->copy()->subDays(9)->toDateTimeString()]);
                    if ($st !== 'requested') {
                        $c->ins('leave_events', ['leave_request_id' => $id, 'user_id' => $owner, 'kind' => $st, 'note' => null, 'created_at' => $s->copy()->subDays(5)->toDateTimeString()]);
                    }
                    if ($st === 'approved') {
                        $c->ins('leave_ledger', ['employee_id' => $e, 'leave_type_id' => $t, 'days' => -$len, 'kind' => 'taken', 'leave_request_id' => $id, 'effective_on' => $s->toDateString(), 'reason' => 'Leave taken', 'user_id' => $owner]);
                    }
                }
            }
        });

        $c->step('rota and attendance', function () use ($c, $owner, $site, $emps) {
            if (! $emps || DB::table('rota_shifts')->exists()) {
                return;
            }
            foreach ($emps as $i => $e) {
                for ($d = 14; $d >= -6; $d--) {
                    if (($d + $i) % 3 === 0) {
                        continue;
                    }
                    $day = Carbon::now()->subDays($d);
                    $start = ($i % 2) ? 14 : 8;
                    $c->ins('rota_shifts', ['site_id' => $site, 'employee_id' => $e, 'work_date' => $day->toDateString(), 'start_time' => sprintf('%02d:00', $start), 'end_time' => sprintf('%02d:00', $start + 8), 'break_minutes' => 30, 'status' => $d < 0 ? 'draft' : 'published', 'created_by' => $owner]);
                    if ($d >= 1) {
                        $in = $day->copy()->setTime($start, $c->between(0, 12));
                        $out = $in->copy()->addHours(8)->addMinutes($c->between(0, 25));
                        $rid = $c->ins('attendance_records', ['employee_id' => $e, 'site_id' => $site, 'source_ref' => "demo-$e-$d", 'source' => 'pos', 'clock_in_at' => $in->toDateTimeString(), 'clock_out_at' => $out->toDateTimeString(), 'orig_in_at' => $in->toDateTimeString(), 'orig_out_at' => $out->toDateTimeString()]);
                        if ($d === 5 && $i < 3) {
                            DB::table('attendance_records')->where('id', $rid)->update(['clock_out_at' => $out->copy()->addMinutes(20)->toDateTimeString(), 'is_corrected' => true]);
                            $c->ins('attendance_corrections', ['attendance_record_id' => $rid, 'action' => 'edit', 'before_at' => $out->toDateTimeString(), 'after_at' => $out->copy()->addMinutes(20)->toDateTimeString(), 'reason' => 'Forgot to clock out; confirmed by the supervisor', 'user_id' => $owner]);
                        }
                    }
                }
            }
        });

        $c->step('staff charges', function () use ($c, $owner, $site, $emps) {
            if (! $emps || DB::table('staff_charges')->exists()) {
                return;
            }
            $c->ins('staff_charges', ['site_id' => $site, 'employee_id' => $emps[0], 'amount_cents' => 35000, 'source' => 'till_shift', 'reason' => 'Till short at close', 'status' => 'open', 'created_by' => $owner, 'created_at' => $c->at(12)]);
            $c->ins('staff_charges', ['site_id' => $site, 'employee_id' => $emps[1] ?? $emps[0], 'amount_cents' => 12000, 'recovered_cents' => 12000, 'source' => 'manual', 'reason' => 'Broken glassware', 'status' => 'settled', 'created_by' => $owner, 'created_at' => $c->at(30)]);
        });

        $c->step('tasks and inspections', function () use ($c, $owner, $site, $emps) {
            if (DB::table('tasks')->exists()) {
                return;
            }
            foreach ([['Deep clean extraction hoods', 'done'], ['Check fridge temperatures', 'done'], ['Restock dry store', 'open'], ['Fire extinguisher check', 'open'], ['Calibrate scales', 'rework']] as $i => [$t, $st]) {
                $tid = $c->ins('tasks', ['site_id' => $site, 'title' => $t, 'kind' => 'task', 'instructions' => 'Follow the SOP and record any issue.', 'priority' => $i % 3, 'estimated_minutes' => 30 + $i * 10, 'work_date' => $c->day($i), 'due_at' => $c->at($i, 17), 'employee_id' => $emps[$i % max(1, count($emps))] ?? null, 'status' => $st, 'steps' => [['text' => 'Prepare', 'done' => true], ['text' => 'Do it', 'done' => $st === 'done'], ['text' => 'Sign off', 'done' => $st === 'done']], 'rework_count' => $st === 'rework' ? 1 : 0]);
                if ($st === 'done') {
                    $c->ins('inspections', ['site_id' => $site, 'name' => $t, 'employee_id' => $emps[0] ?? null, 'task_id' => $tid, 'inspector_id' => $owner, 'zone' => 'Kitchen', 'results' => [['item' => 'Clean', 'ok' => true], ['item' => 'Labelled', 'ok' => $i !== 1]], 'score_pct' => $i === 1 ? 50 : 100, 'pass_mark' => 80, 'passed' => $i !== 1, 'notes' => $i === 1 ? 'Labels missing on two containers' : null, 'inspected_at' => $c->at($i, 18)]);
                }
            }
            foreach (['Opening checklist', 'Closing checklist', 'Food safety and allergens', 'Cash handling and till close', 'Fire and evacuation'] as $i => $title) {
                $c->once('sops', ['title' => $title], ['owner_id' => $owner, 'review_months' => 12, 'next_review_on' => Carbon::now()->addMonths(2 + $i)->toDateString(), 'is_active' => true]);
            }
        });

        $c->step('employee documents', function () use ($c, $owner, $emps) {
            if (! $emps || DB::table('employee_documents')->exists()) {
                return;
            }
            foreach ($emps as $i => $e) {
                $c->ins('employee_documents', ['employee_id' => $e, 'type' => 'contract', 'title' => 'Employment contract', 'reference' => 'EC-'.(100 + $i), 'issued_on' => Carbon::now()->subMonths(12)->toDateString(), 'retain_until' => Carbon::now()->addYears(7)->toDateString(), 'added_by' => $owner]);
                $c->ins('employee_documents', ['employee_id' => $e, 'type' => 'certificate', 'title' => 'Food handler certificate', 'reference' => 'FH-'.(500 + $i), 'issuer' => 'County Public Health', 'issued_on' => Carbon::now()->subMonths(10)->toDateString(), 'expires_on' => Carbon::now()->addDays(($i - 2) * 40)->toDateString(), 'result' => 'pass', 'added_by' => $owner]);
            }
        });

        $c->step('customers', function () use ($c, $owner) {
            foreach (DB::table('customers')->orderBy('id')->limit(10)->pluck('id') as $i => $cid) {
                if (DB::table('customer_addresses')->where('customer_id', $cid)->exists()) {
                    continue;
                }
                $c->ins('customer_addresses', ['customer_id' => $cid, 'label' => 'Home', 'line1' => (10 + $i).' Acacia Avenue', 'area' => 'Kilimani', 'city' => 'Nairobi', 'country' => 'KE', 'instructions' => 'Call on arrival', 'is_default' => true]);
                $c->ins('customer_contacts', ['customer_id' => $cid, 'kind' => 'email', 'value' => "guest$cid@example.com", 'normalized' => "guest$cid@example.com", 'label' => 'Personal', 'is_primary' => true]);
                if ($i % 4 === 0) {
                    $c->ins('customer_requests', ['customer_id' => $cid, 'kind' => $i % 8 === 0 ? 'export' : 'erase', 'status' => $i % 8 === 0 ? 'closed' : 'open', 'note' => 'Customer asked by email', 'outcome' => $i % 8 === 0 ? 'Data export sent' : null, 'opened_by' => $owner, 'closed_by' => $i % 8 === 0 ? $owner : null, 'closed_at' => $i % 8 === 0 ? $c->at(3) : null]);
                }
            }
        });

        $c->step('reports, templates and notifications', function () use ($c, $owner) {
            foreach ([['Weekly sales by site', 'sales'], ['Stock variance this month', 'stock'], ['Payroll summary', 'payroll']] as [$n, $t]) {
                $c->once('saved_reports', ['name' => $n, 'user_id' => $owner], ['type' => $t, 'params' => ['range' => 'last_30_days'], 'sort_col' => 'date', 'sort_dir' => 'desc', 'shared' => true]);
            }
            foreach ([['receipt', 'Receipt with logo'], ['invoice', 'Standard invoice'], ['quote', 'Event quote']] as [$d, $n]) {
                $c->once('document_templates', ['doc_type' => $d, 'name' => $n], ['is_default' => true, 'is_active' => true, 'config' => ['footer' => 'Thank you for dining with us', 'show_vat' => true], 'updated_by' => $owner]);
            }
            foreach (['Stock count is waiting for approval', 'Three certificates expire within 30 days', 'Bank statement imported with 1 unmatched line'] as $i => $m) {
                $c->ins('notifications', ['id' => (string) \Illuminate\Support\Str::uuid(), 'type' => 'App\\Notifications\\Demo', 'notifiable_type' => 'App\\Models\\User', 'notifiable_id' => $owner, 'data' => json_encode(['message' => $m]), 'read_at' => $i === 2 ? now() : null]);
            }
        });

        $c->step('till roles and overrides', function () use ($c, $owner, $emps) {
            $roles = [
                ['head_chef', 'Head chef', 'kitchen', ['kds.view', 'kds.bump', 'inventory.view', 'waste.record']],
                ['chef', 'Chef', 'kitchen', ['kds.view', 'kds.bump']],
                ['cashier', 'Cashier', 'cashier', ['sale.create', 'payment.take', 'shift.open', 'shift.close']],
                ['waiter', 'Waiter', 'server', ['sale.create', 'order.send', 'table.transfer']],
                ['shift_supervisor', 'Shift supervisor', 'manager', ['sale.create', 'payment.take', 'void.approve', 'discount.approve', 'shift.close']],
            ];
            foreach ($roles as [$code, $name, $pos, $perms]) {
                $c->once('pos_role_templates', ['code' => $code], ['name' => $name, 'pos_role' => $pos, 'permissions' => $perms, 'denied' => [], 'is_active' => true]);
            }
            if ($emps && ! DB::table('pos_permission_overrides')->exists()) {
                $c->ins('pos_permission_overrides', ['subject_type' => 'employee', 'subject_id' => $emps[0], 'code' => 'void.approve', 'effect' => 'allow', 'created_by' => $owner]);
                $c->ins('pos_permission_overrides', ['subject_type' => 'employee', 'subject_id' => $emps[1] ?? $emps[0], 'code' => 'discount.approve', 'effect' => 'deny', 'created_by' => $owner]);
            }
        });

        $c->step('audit and backups', function () use ($c, $owner) {
            if (DB::table('backup_records')->exists()) {
                return;
            }
            foreach ([21, 14, 7, 1] as $i => $ago) {
                $c->ins('backup_records', ['status' => $i === 1 ? 'failed' : 'ok', 'path' => 'backups/demo-'.$ago.'.zip', 'bytes' => 18000000 + $i * 650000, 'checksum' => hash('sha256', "bk$ago"), 'offsite_ok' => $i !== 1, 'message' => $i === 1 ? 'Offsite copy timed out' : 'Backup complete', 'verified_at' => $c->at($ago - 1), 'verified_ok' => $i !== 1, 'verified_how' => 'checksum', 'created_by' => $owner, 'created_at' => $c->at($ago, 2)]);
            }
            foreach (['settings.update' => 'setting', 'user.login' => 'user', 'role.update' => 'role', 'price.change' => 'item'] as $act => $type) {
                Audit::record($act, $type, 1, null, ['demo' => true]);
            }
        });
    }
}
