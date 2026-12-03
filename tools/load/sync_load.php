#!/usr/bin/env php
<?php
/**
 * Load and replay test for the POS → Back Office sync endpoint. No dependencies; run it against a STAGING Back Office, never production.
 *
 *   php tools/load/sync_load.php --url=https://staging.example.com --token=SITE_TOKEN --orders=5000 --batch=100 --concurrency=8 \
 *       --p95-ms=800 --max-error-rate=0.01
 *   php tools/load/sync_load.php --dry-run --orders=3          (prints the first batch, sends nothing)
 *
 * It sends `orders` paid orders (a payment.succeeded and an order.closed each) in batches, `concurrency` batches at a time, then:
 *   1. replays the first batches and requires every event to come back as a duplicate (idempotency under load),
 *   2. prints throughput and latency percentiles and exits 1 if a target is missed or any batch failed.
 * Use a dedicated test site and token. Events carry the run id, so they are easy to find and delete afterwards.
 */
$o = getopt('', ['url:', 'token:', 'orders::', 'batch::', 'concurrency::', 'p95-ms::', 'max-error-rate::', 'terminal::', 'dry-run', 'help']);
if (isset($o['help']) || (! isset($o['dry-run']) && (empty($o['url']) || empty($o['token'])))) {
    fwrite(STDERR, "Usage: php tools/load/sync_load.php --url=https://host --token=SITE_TOKEN [--orders=1000] [--batch=100] [--concurrency=4] [--p95-ms=1000] [--max-error-rate=0.01] [--dry-run]\n");
    exit(2);
}
$orders = max(1, (int) ($o['orders'] ?? 1000));
$batch = max(1, min(500, (int) ($o['batch'] ?? 100)));
$conc = max(1, min(64, (int) ($o['concurrency'] ?? 4)));
$p95Target = (float) ($o['p95-ms'] ?? 1000);
$errTarget = (float) ($o['max-error-rate'] ?? 0.01);
$terminal = (string) ($o['terminal'] ?? 'LOAD1');
$run = 'ld'.date('His').substr(bin2hex(random_bytes(3)), 0, 4);
$base = 900000000 + (int) (microtime(true) * 10) % 90000000;     // order ids far from real ones

/** @return list<array<string, mixed>> */
function eventsForOrder(string $run, int $id, string $at): array
{
    $total = 500 + ($id % 50) * 100;

    return [
        ['event_id' => "payment.succeeded:$run-$id", 'type' => 'payment.succeeded', 'occurred_at' => $at, 'payload' => ['payment_id' => $id, 'order_id' => $id, 'method' => 'cash', 'tender_label' => 'Cash', 'amount_cents' => $total, 'paid_at' => $at, 'currency' => 'KES']],
        ['event_id' => "order.closed:$run-$id", 'type' => 'order.closed', 'occurred_at' => $at, 'payload' => ['order_id' => $id, 'order_type' => 'table', 'waiter' => 'Load', 'table' => 'T'.($id % 20), 'closed_at' => $at, 'subtotal_cents' => $total, 'tax_cents' => (int) round($total * 0.138), 'total_cents' => $total,
            'currency' => 'KES', 'lines' => [['name' => 'Load item', 'qty' => 1, 'unit_price_cents' => $total, 'total_cents' => $total]]]],
    ];
}

$batches = [];
$cur = [];
for ($i = 0; $i < $orders; $i++) {
    $at = gmdate('Y-m-d\TH:i:s\Z', time() - ($orders - $i));
    foreach (eventsForOrder($run, $base + $i, $at) as $e) {
        $cur[] = $e;
    }
    if (count($cur) >= $batch) {
        $batches[] = $cur;
        $cur = [];
    }
}
$cur && $batches[] = $cur;

if (isset($o['dry-run'])) {
    echo json_encode(['run' => $run, 'batches' => count($batches), 'first_batch' => array_slice($batches[0], 0, 2)], JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$url = rtrim((string) $o['url'], '/').'/api/v1/sync/events';

/** Send batches with limited concurrency. @return list<array{ms: float, code: int, accepted: int, duplicates: int, rejected: int}> */
function send(array $batches, string $url, string $token, string $terminal, int $conc): array
{
    $mh = curl_multi_init();
    $results = [];
    $active = [];
    $next = 0;
    $total = count($batches);
    $start = function () use (&$next, &$active, $batches, $url, $token, $terminal, $mh, $total) {
        if ($next >= $total) {
            return;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer '.$token, 'Content-Type: application/json', 'Accept: application/json', 'X-Correlation-Id: load-'.bin2hex(random_bytes(6))],
            CURLOPT_POSTFIELDS => json_encode(['terminal' => $terminal, 'events' => $batches[$next]])]);
        curl_multi_add_handle($mh, $ch);
        $active[(int) $ch] = [$ch, $next++];
    };
    for ($i = 0; $i < $conc; $i++) {
        $start();
    }
    while ($active) {
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            [$ch, $idx] = $active[(int) $info['handle']];
            $body = json_decode((string) curl_multi_getcontent($ch), true) ?: [];
            $results[$idx] = ['ms' => curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000, 'code' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'accepted' => count($body['accepted'] ?? []),
                'duplicates' => count($body['duplicates'] ?? []), 'rejected' => count($body['rejected'] ?? [])];
            unset($active[(int) $ch]);
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $start();
        }
        $running && curl_multi_select($mh, 0.2);
    }
    curl_multi_close($mh);
    ksort($results);

    return array_values($results);
}

function pct(array $v, float $p): float
{
    if (! $v) {
        return 0.0;
    }
    sort($v);

    return round($v[(int) max(0, min(count($v) - 1, ceil($p / 100 * count($v)) - 1))], 1);
}

$t0 = microtime(true);
$res = send($batches, $url, (string) $o['token'], $terminal, $conc);
$secs = max(0.001, microtime(true) - $t0);
$bad = array_filter($res, fn ($r) => $r['code'] !== 200);
$events = array_sum(array_map('count', $batches));
$accepted = array_sum(array_column($res, 'accepted'));
$rejected = array_sum(array_column($res, 'rejected'));
$ms = array_column($res, 'ms');

// Replay: the first batches again, concurrently. Everything must be a duplicate.
$replayBatches = array_slice($batches, 0, min(count($batches), max(2, $conc)));
$replay = send($replayBatches, $url, (string) $o['token'], $terminal, $conc);
$replayEvents = array_sum(array_map('count', $replayBatches));
$replayDup = array_sum(array_column($replay, 'duplicates'));
$replayNew = array_sum(array_column($replay, 'accepted'));

$summary = [
    'run' => $run, 'orders' => $orders, 'events' => $events, 'batches' => count($batches), 'concurrency' => $conc, 'seconds' => round($secs, 2), 'events_per_second' => round($events / $secs, 1),
    'latency_ms' => ['p50' => pct($ms, 50), 'p95' => pct($ms, 95), 'p99' => pct($ms, 99), 'max' => round($ms ? max($ms) : 0, 1)],
    'batches_failed' => count($bad), 'error_rate' => round(count($bad) / max(1, count($batches)), 4), 'events_accepted' => $accepted, 'events_rejected' => $rejected,
    'replay' => ['events' => $replayEvents, 'duplicates' => $replayDup, 'newly_accepted' => $replayNew, 'idempotent' => $replayNew === 0 && $replayDup === $replayEvents],
];
$fails = [];
if ($summary['latency_ms']['p95'] > $p95Target) {
    $fails[] = 'p95 '.$summary['latency_ms']['p95'].' ms is above the target '.$p95Target.' ms';
}
if ($summary['error_rate'] > $errTarget) {
    $fails[] = 'error rate '.$summary['error_rate'].' is above '.$errTarget;
}
if ($rejected > 0) {
    $fails[] = $rejected.' event(s) were rejected';
}
if ($accepted !== $events) {
    $fails[] = 'only '.$accepted.' of '.$events.' events were accepted';
}
if (! $summary['replay']['idempotent']) {
    $fails[] = 'the replay was not fully idempotent';
}
$summary['result'] = $fails ? 'FAIL' : 'PASS';
$summary['failures'] = $fails;
echo json_encode($summary, JSON_PRETTY_PRINT), "\n";
exit($fails ? 1 : 0);
