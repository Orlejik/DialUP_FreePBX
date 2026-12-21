<?php

// Dial Up concurrency test.
// PHP 7.4 / MariaDB 5.5.
// Test database only. No AMI or Originate.

if (PHP_SAPI !== 'cli' || $argc !== 3) {
    fwrite(STDERR, "Usage: php concurrency_test_268.php CALL_ID TOKEN\n");
    exit(1);
}

$callId = (int)$argv[1];
$token = (string)$argv[2];

if ($callId <= 0 || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
    fwrite(STDERR, "Invalid test parameters\n");
    exit(1);
}

require_once '/opt/dialup/call_lifecycle_v02_work.php';

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=dialup_test_268;charset=utf8mb4',
        'root',
        '',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $db->exec("SET SESSION innodb_lock_wait_timeout = 3");

    $started = microtime(true);

    $result = dialupOriginateAccepted(
        $db,
        $callId,
        $token
    );

    echo json_encode([
        'pid' => getmypid(),
        'call_id' => $callId,
        'success' => $result,
        'duration_ms' => round((microtime(true) - $started) * 1000, 2)
    ], JSON_UNESCAPED_SLASHES) . PHP_EOL;

    exit($result ? 0 : 2);

} catch (Throwable $e) {
    fwrite(STDERR, json_encode([
        'pid' => getmypid(),
        'call_id' => $callId,
        'error' => $e->getMessage()
    ]) . PHP_EOL);

    exit(1);
}
