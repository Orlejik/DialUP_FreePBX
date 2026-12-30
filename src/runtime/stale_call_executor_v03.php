<?php
// Dial Up Stale Call Executor V03
// Dry-run by default. Production execution requires root-owned gate.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--dry-run', '--execute'], true)) {
    fwrite(STDERR, "Usage: php stale_call_executor_v03.php --dry-run|--execute\n");
    exit(2);
}

$execute = $argv[1] === '--execute';
$gate = '/etc/dialup/enable-stale-recovery';

if ($execute) {
    if (
        !function_exists('posix_geteuid') ||
        posix_geteuid() !== 0 ||
        !is_file($gate) ||
        fileowner($gate) !== 0 ||
        (fileperms($gate) & 0022) !== 0 ||
        trim((string)file_get_contents($gate)) !== 'ENABLED'
    ) {
        fwrite(STDERR, "EXECUTION BLOCKED: activation gate missing or invalid\n");
        exit(3);
    }
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/stale_call_ami_guard_v02.php';

$db = FreePBX::Database();

if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
    throw new RuntimeException('Unexpected database');
}

$db->exec("SET SESSION innodb_lock_wait_timeout = 3");

$stmt = $db->query("
    SELECT id
    FROM dialup_calls
    WHERE status = 'reserved'
      AND action_id IS NULL
      AND started_at IS NULL
      AND call_id IS NULL
      AND updated_at <= DATE_SUB(NOW(), INTERVAL 180 SECOND)
    ORDER BY updated_at ASC, id ASC
    LIMIT 20
");

$ids = $stmt->fetchAll(PDO::FETCH_COLUMN);

echo "DIAL UP RECOVERY EXECUTOR V03\n";
echo "Mode: " . ($execute ? 'EXECUTE' : 'DRY RUN') . "\n";
echo "Candidates: " . count($ids) . "\n";

$released = 0;
$review = 0;
$errors = 0;

foreach ($ids as $id) {
    $callId = (int)$id;

    if (!$execute) {
        echo "CALL {$callId}: WOULD_VERIFY_PRE_DISPATCH\n";
        continue;
    }

    try {
        // Fresh AMI snapshot + transactional DB revalidation.
        $result = dialupReleaseStalePreDispatchChecked(
            $db,
            $callId
        );

        $status = (string)($result['status'] ?? 'unknown');

        if ($status === 'released') {
            $released++;
        } else {
            $review++;
        }

        echo "CALL {$callId}: {$status}\n";

    } catch (Throwable $e) {
        $errors++;
        error_log(
            "DialUp Recovery Call {$callId}: " . $e->getMessage()
        );
        echo "CALL {$callId}: ERROR_REQUIRES_REVIEW\n";
    }
}

echo "SUMMARY: released={$released} review={$review} errors={$errors}\n";

exit($errors > 0 ? 1 : 0);
