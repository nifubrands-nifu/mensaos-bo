<?php

namespace App\Services;

use App\Models\PurchaseOrder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filters for the purchase "List of Orders" (stores, period, statuses, suppliers, problems).
 * Everything is validated against a fixed list; unknown values are dropped, never passed to SQL.
 * Site scope is applied last and cannot be widened by the filters.
 */
class OrderListFilter
{
    public const STATUSES = ['draft', 'submitted', 'approved', 'partially_received', 'received', 'closed', 'cancelled'];
    public const PROBLEMS = [
        'late' => 'Late delivery',
        'send_late' => 'Send before time expires',
    ];
    public const COLUMNS = ['number' => 'Number', 'site' => 'Site', 'supplier' => 'Supplier', 'status' => 'Status', 'expected' => 'Expected', 'lines' => 'Lines', 'total' => 'Total'];
    /** Group labels used by the doc (Scheduled/Expected/Delivered/Canceled) mapped onto the real statuses. */
    public const GROUPS = [
        'scheduled' => ['Scheduled', ['draft', 'submitted']],
        'expected' => ['Expected', ['approved', 'partially_received']],
        'delivered' => ['Delivered', ['received', 'closed']],
        'canceled' => ['Canceled', ['cancelled']],
    ];

    public static function parse(array $in): array
    {
        $ids = fn ($v) => array_values(array_unique(array_filter(array_map('intval', (array) $v), fn ($x) => $x > 0)));
        $date = fn ($v) => (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false) ? $v : null;
        $from = $date($in['from'] ?? null);
        $to = $date($in['to'] ?? null);
        if ($from && $to && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $cols = array_values(array_intersect((array) ($in['cols'] ?? array_keys(self::COLUMNS)), array_keys(self::COLUMNS)));

        return [
            'sites' => $ids($in['sites'] ?? []),
            'suppliers' => $ids($in['suppliers'] ?? []),
            'statuses' => array_values(array_intersect((array) ($in['statuses'] ?? []), self::STATUSES)),
            'groups' => array_values(array_intersect((array) ($in['groups'] ?? []), array_keys(self::GROUPS))),
            'problems' => array_values(array_intersect((array) ($in['problems'] ?? []), array_keys(self::PROBLEMS))),
            'from' => $from, 'to' => $to,
            'q' => mb_substr(trim((string) ($in['q'] ?? '')), 0, 40),
            'cols' => $cols ?: array_keys(self::COLUMNS),
        ];
    }

    public static function query(array $f, ?array $siteScope): Builder
    {
        $q = PurchaseOrder::query();
        if ($siteScope !== null) {
            $q->whereIn('site_id', $siteScope);
        }
        if ($f['sites']) {
            $q->whereIn('site_id', $f['sites']);
        }
        if ($f['suppliers']) {
            $q->whereIn('supplier_id', $f['suppliers']);
        }
        $statuses = $f['statuses'];
        foreach ($f['groups'] as $g) {
            $statuses = array_merge($statuses, self::GROUPS[$g][1]);
        }
        if ($statuses) {
            $q->whereIn('status', array_unique($statuses));
        }
        if ($f['from']) {
            $q->whereDate('created_at', '>=', $f['from']);
        }
        if ($f['to']) {
            $q->whereDate('created_at', '<=', $f['to']);
        }
        if ($f['q'] !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $f['q']).'%';
            $q->where('number', 'like', $like);
        }
        if ($f['problems']) {
            $today = now()->toDateString();
            $q->where(function ($w) use ($f, $today) {
                if (in_array('late', $f['problems'], true)) {
                    $w->orWhere(fn ($x) => $x->whereIn('status', ['approved', 'partially_received'])->whereNotNull('expected_date')->whereDate('expected_date', '<', $today));
                }
                if (in_array('send_late', $f['problems'], true)) {
                    // not yet approved, and the delivery date is today or already past: it can no longer go out in time
                    $w->orWhere(fn ($x) => $x->whereIn('status', ['draft', 'submitted'])->whereNotNull('expected_date')->whereDate('expected_date', '<=', $today));
                }
            });
        }

        return $q;
    }

    /** Active-filter chips: [label, query key to remove, value] */
    public static function chips(array $f, array $sites, array $suppliers): array
    {
        $c = [];
        foreach ($f['sites'] as $id) {
            $c[] = ['Store: '.($sites[$id] ?? '#'.$id), 'sites', $id];
        }
        foreach ($f['suppliers'] as $id) {
            $c[] = ['Supplier: '.($suppliers[$id] ?? '#'.$id), 'suppliers', $id];
        }
        foreach ($f['groups'] as $g) {
            $c[] = [self::GROUPS[$g][0], 'groups', $g];
        }
        foreach ($f['statuses'] as $s) {
            $c[] = ['Status: '.str_replace('_', ' ', $s), 'statuses', $s];
        }
        foreach ($f['problems'] as $p) {
            $c[] = ['Problem: '.self::PROBLEMS[$p], 'problems', $p];
        }
        if ($f['from']) {
            $c[] = ['From '.$f['from'], 'from', $f['from']];
        }
        if ($f['to']) {
            $c[] = ['To '.$f['to'], 'to', $f['to']];
        }
        if ($f['q'] !== '') {
            $c[] = ['Number: '.$f['q'], 'q', $f['q']];
        }

        return $c;
    }
}
