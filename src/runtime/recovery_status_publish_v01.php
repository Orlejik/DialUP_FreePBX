<?php
// Dial Up Recovery Status Publisher V01
// Publishes monitoring metadata only. No DB or AMI access.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['ok', 'error', 'timeout'], true)) {
    fwrite(STDERR, "Invalid publisher arguments\n");
    exit(2);
}

$path = '/run/dialup-recovery-status.json';
$previous = [];

if (is_file($path)) {
    $previous = json_decode(
        (string)file_get_contents($path),
        true
    ) ?: [];
}

$now = time();
$result = $argv[1];

$gate = '/etc/dialup/enable-stale-recovery';
$autoRecovery = is_file($gate)
    && fileowner($gate) === 0
    && (fileperms($gate) & 0022) === 0
    && trim((string)file_get_contents($gate)) === 'ENABLED';

$data = [
    'mode' => $autoRecovery ? 'pre_dispatch_auto' : 'monitoring_only',
    'result' => $result,
    'checked_at' => date('c', $now),
    'checked_at_unix' => $now,
    'last_success_at' => $result === 'ok'
        ? date('c', $now)
        : ($previous['last_success_at'] ?? null)
];

$tmp = tempnam('/run', '.dialup-recovery-status-');

if ($tmp === false) {
    throw new RuntimeException('Cannot create status file');
}

try {
    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    );

    if ($json === false ||
        file_put_contents($tmp, $json . "\n") === false ||
        !chmod($tmp, 0644) ||
        !rename($tmp, $path)) {
        throw new RuntimeException('Cannot publish status');
    }
} finally {
    if (is_file($tmp)) {
        unlink($tmp);
    }
}

echo "Recovery status published: {$result}\n";
