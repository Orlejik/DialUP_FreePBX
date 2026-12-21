<?php
declare(strict_types=1);

// STAGED RECOVERY INSPECTOR V03.
// Read-only. Never authorizes automatic journal deletion.

$default = '/opt/dialup/priority_cycle_v23_state_staged.json';
$path = $argv[1] ?? $default;

echo "=== PRIORITY CYCLE RECOVERY INSPECTOR V03 ===\n";
echo "MODE: READ_ONLY\n";

if (count($argv) > 2 || !is_string($path) || $path === '') {
    echo "RECOVERY_STATUS: INVALID_ARGUMENTS\n";
    exit(2);
}

if (!file_exists($path) && !is_link($path)) {
    echo "RECOVERY_STATUS: CLEAR\n";
    echo "JOURNAL: ABSENT\n";
    exit(0);
}

if (is_link($path) || !is_file($path)) {
    echo "RECOVERY_STATUS: UNSAFE_JOURNAL\n";
    echo "RECOVERY_ACTION: PRESERVE_AND_INVESTIGATE\n";
    exit(2);
}

clearstatcache(true, $path);

$size = filesize($path);
$perms = fileperms($path);
$owner = fileowner($path);

if (
    $size === false ||
    $size < 2 ||
    $size > 1048576 ||
    $perms === false ||
    ($perms & 0077) !== 0 ||
    $owner !== 0
) {
    echo "RECOVERY_STATUS: INVALID_JOURNAL_METADATA\n";
    echo "RECOVERY_ACTION: PRESERVE_AND_INVESTIGATE\n";
    exit(2);
}

$data = json_decode(
    (string)file_get_contents($path),
    true
);

$validPhases = [
    'FIRST_WAVE_PREPARED',
    'FIRST_WAVE_LAUNCHING',
    'FIRST_WAVE_RUNNING',
    'FIRST_WAVE_OVERDUE',
    'FIRST_WAVE_COLLECTING',
    'SECOND_WAVE_PREPARED',
    'SECOND_WAVE_LAUNCHING',
    'SECOND_WAVE_RUNNING',
    'SECOND_WAVE_OVERDUE',
    'SECOND_WAVE_COLLECTING',
    'CYCLE_COMPLETED'
];

if (
    !is_array($data) ||
    ($data['version'] ?? null) !== 23 ||
    ($data['manual_review_required'] ?? null) !== true ||
    !is_string($data['cycle_id'] ?? null) ||
    $data['cycle_id'] === '' ||
    strlen($data['cycle_id']) > 128 ||
    !in_array($data['phase'] ?? null, $validPhases, true) ||
    !is_numeric($data['owner_pid'] ?? null) ||
    (int)$data['owner_pid'] <= 1 ||
    !is_array($data['workers'] ?? null)
) {
    echo "RECOVERY_STATUS: INVALID_JOURNAL_CONTENT\n";
    echo "RECOVERY_ACTION: PRESERVE_AND_INVESTIGATE\n";
    exit(2);
}

$pid = (int)$data['owner_pid'];
$phase = (string)$data['phase'];

$cmdline = @file_get_contents(
    '/proc/'.$pid.'/cmdline'
);

$args = is_string($cmdline)
    ? explode("\0", trim($cmdline, "\0"))
    : [];

$allowedOwners = [
    '/opt/dialup/priority_orchestrator_v23_staged.php',
    '/opt/dialup/priority_orchestrator_v24_staged.php',
    '/opt/dialup/priority_orchestrator_v25_staged.php',
    '/opt/dialup/priority_orchestrator_v26_staged.php'
];

$ownerPossible =
    count(array_intersect($allowedOwners, $args)) > 0;

echo 'CYCLE_ID: '.$data['cycle_id']."\n";
echo 'PHASE: '.$phase."\n";
echo 'OWNER_PID: '.$pid."\n";

echo 'OWNER_PROCESS: '.
    ($ownerPossible ? 'POSSIBLY_ACTIVE' : 'NOT_MATCHED').
    "\n";

$workers = $data['workers'];

if (count($workers) > 32) {
    echo "RECOVERY_STATUS: INVALID_WORKER_COUNT\n";
    echo "RECOVERY_ACTION: PRESERVE_AND_INVESTIGATE\n";
    exit(2);
}

foreach ($workers as $key => $worker) {
    if (
        !is_array($worker) ||
        !is_string($key) ||
        strlen($key) > 80
    ) {
        echo "RECOVERY_STATUS: INVALID_WORKER_RECORD\n";
        echo "RECOVERY_ACTION: PRESERVE_AND_INVESTIGATE\n";
        exit(2);
    }

    $childPid = (int)($worker['pid'] ?? 0);

    $childCmd = $childPid > 1
        ? @file_get_contents(
            '/proc/'.$childPid.'/cmdline'
        )
        : false;

    $childArgs = is_string($childCmd)
        ? explode("\0", trim($childCmd, "\0"))
        : [];

    $childMatches = in_array(
        '/opt/dialup/engine_priority_v11_staged.php',
        $childArgs,
        true
    );

    $state = (string)($worker['state'] ?? 'unknown');

    $exitCode = array_key_exists('exit_code', $worker)
        ? (string)$worker['exit_code']
        : 'unknown';

    echo 'WORKER: '.
        preg_replace('/[^A-Za-z0-9:_-]/', '_', $key).
        ' PID='.$childPid.
        ' STATE='.preg_replace(
            '/[^A-Za-z0-9_-]/',
            '_',
            $state
        ).
        ' EXIT='.$exitCode.
        ' PROCESS='.
        ($childMatches ? 'POSSIBLY_ACTIVE' : 'NOT_MATCHED').
        "\n";
}

echo 'RECOVERY_STATUS: '.
    ($ownerPossible
        ? 'OWNER_POSSIBLY_ACTIVE'
        : 'ORPHANED_JOURNAL').
    "\n";

echo "RECOVERY_ACTION: PRESERVE_JOURNAL_AND_RECONCILE_DB_AMI_CDR\n";
echo "AUTO_DELETE: DISABLED\n";

// A journal always requires review, even if its PID appears active.
exit(2);
