<?php
/*
 | DMS load test driver. Acts like many enrolled agents: every request is signed with the device's Ed25519 key exactly as the agent
 | signs it (method, path, timestamp, nonce, device id, SHA-256 of the body), so the server does the full device authentication.
 |
 |   1. On a STAGING server:  php artisan dms:loadtest:devices seed --count=500 --out=devices.json
 |   2. Here:                 php dms-loadtest.php --base=https://staging.example/api/v1 --devices=devices.json --concurrency=50 --duration=120
 |   3. Afterwards:           php artisan dms:loadtest:devices purge   (and delete devices.json)
 |
 | Mix per device cycle (like the agent's loop): check-in, then heartbeat, signed-in users and, every 5th cycle, the policy list.
 | Several --base values are used round-robin (for example several workers). Needs PHP with curl and sodium. Report: requests,
 | errors and latency percentiles per endpoint, and requests per second.
 */

$opts = getopt('', ['base:', 'devices:', 'concurrency::', 'duration::', 'insecure', 'json::']);
$bases = array_values(array_filter((array) ($opts['base'] ?? [])));
$devicesFile = (string) ($opts['devices'] ?? '');
if ($bases === [] || $devicesFile === '' || ! is_file($devicesFile)) {
    fwrite(STDERR, "usage: php dms-loadtest.php --base=<api base, e.g. https://host/api/v1> [--base=...] --devices=devices.json [--concurrency=50] [--duration=60] [--insecure] [--json=report.json]\n");
    exit(2);
}
$devices = json_decode((string) file_get_contents($devicesFile), true)['devices'] ?? [];
if ($devices === []) {
    fwrite(STDERR, "no devices in $devicesFile\n");
    exit(2);
}
$concurrency = max(1, (int) ($opts['concurrency'] ?? 50));
$duration = max(5, (int) ($opts['duration'] ?? 60));
$insecure = isset($opts['insecure']);

function signed(array $device, string $base, string $method, string $endpoint, ?array $body, bool $insecure)
{
    $url = rtrim($base, '/').'/'.ltrim($endpoint, '/');
    $raw = $body === null ? '' : json_encode($body);
    $path = (string) parse_url($url, PHP_URL_PATH).(($q = parse_url($url, PHP_URL_QUERY)) ? '?'.$q : '');
    $ts = (string) time();
    $nonce = bin2hex(random_bytes(16));
    $message = implode("\n", [strtoupper($method), $path, $ts, $nonce, $device['id'], hash('sha256', $raw)]);
    $signature = base64_encode(sodium_crypto_sign_detached($message, base64_decode($device['secret_key'])));
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-DMS-Device-Id: '.$device['id'],
            'X-DMS-Timestamp: '.$ts, 'X-DMS-Nonce: '.$nonce, 'X-DMS-Signature: '.$signature],
        CURLOPT_SSL_VERIFYPEER => ! $insecure, CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
    ]);
    if ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    }

    return $ch;
}

function nextRequest(array $device, int $cycle, int $step): array
{
    $id = $device['id'];
    return match ($step) {
        0 => ['checkin', 'POST', 'device/checkin', ['device_id' => $id, 'agent_version' => '1.9.0', 'hostname' => $device['hostname'], 'os_name' => 'Windows 11 Enterprise', 'os_version' => '10.0.26100', 'checkin_id' => bin2hex(random_bytes(8)), 'inventory_mode' => 'unchanged']],
        1 => ['heartbeat', 'POST', 'device/heartbeat', ['device_id' => $id, 'agent_version' => '1.9.0']],
        2 => ['signed-in-users', 'POST', 'device/signed-in-users', ['device_id' => $id, 'accounts' => $cycle % 3 === 0 ? [] : ['LOADTEST\\student'.str_pad((string) ($cycle % 50), 3, '0', STR_PAD_LEFT)]]],
        default => ['policies', 'GET', 'device/policies?device_id='.$id, null],
    };
}

$mh = curl_multi_init();
$active = [];
$stats = [];
$cursor = 0;
$deviceState = [];
$end = microtime(true) + $duration;
$started = microtime(true);
$launch = function () use (&$cursor, &$active, &$deviceState, $devices, $bases, $mh, $insecure) {
    // Devices take turns; each turn is one step of that device's own cycle (check-in, heartbeat, signed-in users, every 5th cycle policies).
    $device = $devices[$cursor % count($devices)];
    $state = $deviceState[$device['id']] ?? ['cycle' => 0, 'step' => 0];
    $steps = $state['cycle'] % 5 === 0 ? 4 : 3;
    [$name, $method, $endpoint, $body] = nextRequest($device, $state['cycle'], $state['step']);
    $state['step']++;
    if ($state['step'] >= $steps) {
        $state = ['cycle' => $state['cycle'] + 1, 'step' => 0];
    }
    $deviceState[$device['id']] = $state;
    $base = $bases[$cursor % count($bases)];
    $cursor++;
    $ch = signed($device, $base, $method, $endpoint, $body, $insecure);
    curl_multi_add_handle($mh, $ch);
    $active[(int) $ch] = ['name' => $name, 'start' => microtime(true)];
};
for ($i = 0; $i < $concurrency; $i++) {
    $launch();
}
while ($active !== []) {
    curl_multi_exec($mh, $running);
    curl_multi_select($mh, 0.05);
    while ($info = curl_multi_info_read($mh)) {
        $ch = $info['handle'];
        $meta = $active[(int) $ch];
        unset($active[(int) $ch]);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ms = (microtime(true) - $meta['start']) * 1000;
        $s = &$stats[$meta['name']];
        $s['n'] = ($s['n'] ?? 0) + 1;
        $s['lat'][] = $ms;
        if ($info['result'] !== CURLE_OK || $code < 200 || $code >= 300) {
            $s['errors'] = ($s['errors'] ?? 0) + 1;
            // The device API answers refusals with a reason code (replay_detected, invalid_signature, ...): count them apart.
            $reason = json_decode((string) curl_multi_getcontent($ch), true)['reason'] ?? null;
            $key = $info['result'] !== CURLE_OK ? 'curl '.curl_strerror($info['result']) : 'HTTP '.$code.(is_string($reason) ? ' '.substr($reason, 0, 40) : '');
            $s['codes'][$key] = ($s['codes'][$key] ?? 0) + 1;
        }
        unset($s);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        if (microtime(true) < $end) {
            $launch();
        }
    }
}
$elapsed = microtime(true) - $started;
$pct = function (array $values, float $p): float {
    sort($values);
    return $values === [] ? 0.0 : $values[(int) min(count($values) - 1, floor($p / 100 * count($values)))];
};
$report = ['duration_s' => round($elapsed, 1), 'concurrency' => $concurrency, 'devices' => count($devices), 'endpoints' => []];
$total = 0;
$errors = 0;
printf("%-16s %8s %7s %8s %8s %8s %8s\n", 'endpoint', 'requests', 'errors', 'p50 ms', 'p95 ms', 'p99 ms', 'max ms');
foreach ($stats as $name => $s) {
    $row = ['requests' => $s['n'], 'errors' => $s['errors'] ?? 0, 'p50' => round($pct($s['lat'], 50)), 'p95' => round($pct($s['lat'], 95)), 'p99' => round($pct($s['lat'], 99)), 'max' => round(max($s['lat'])), 'codes' => $s['codes'] ?? []];
    $report['endpoints'][$name] = $row;
    $total += $row['requests'];
    $errors += $row['errors'];
    printf("%-16s %8d %7d %8d %8d %8d %8d %s\n", $name, $row['requests'], $row['errors'], $row['p50'], $row['p95'], $row['p99'], $row['max'], $row['codes'] ? json_encode($row['codes']) : '');
}
$report['requests'] = $total;
$report['errors'] = $errors;
$report['requests_per_second'] = round($total / max(0.001, $elapsed), 1);
printf("total %d requests in %.1f s = %.1f req/s, %d errors (%.2f%%)\n", $total, $elapsed, $report['requests_per_second'], $errors, $total ? 100 * $errors / $total : 0);
if (! empty($opts['json'])) {
    file_put_contents((string) $opts['json'], json_encode($report, JSON_PRETTY_PRINT));
}
exit($errors > 0 ? 1 : 0);
