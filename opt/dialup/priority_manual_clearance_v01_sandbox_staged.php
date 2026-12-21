<?php
declare(strict_types=1);

function blockClearance(string $reason): void
{
    echo "CLEARANCE_RESULT: BLOCKED\n";
    echo "REASON: ".$reason."\n";
    exit(2);
}

$mountInfo = @file(
    '/proc/self/mountinfo',
    FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
);

if (!is_array($mountInfo)) {
    blockClearance('SANDBOX_MOUNTINFO_UNAVAILABLE');
}

foreach (['/opt/dialup', '/run', '/var/lib/mysql'] as $mountPath) {
    $private = false;

    foreach ($mountInfo as $line) {
        $parts = explode(' ', $line);

        if (
            ($parts[4] ?? '') === $mountPath &&
            strpos($line, ' - tmpfs ') !== false
        ) {
            $private = true;
            break;
        }
    }

    if (!$private) {
        blockClearance('SANDBOX_PRIVATE_MOUNT_REQUIRED');
    }
}

if (
    $GLOBALS['argc'] !== 3 ||
    !preg_match('/^--cycle=([0-9a-f]{32})$/D', $GLOBALS['argv'][1], $cm) ||
    !preg_match('/^--sha=([0-9a-f]{64})$/D', $GLOBALS['argv'][2], $hm)
) {
    blockClearance('INVALID_MANUAL_CONFIRMATION');
}

$cycle = $cm[1];
$expectedHash = $hm[1];
$journal = '/opt/dialup/priority_cycle_v23_state_staged.json';

if (!is_dir('/run/dialup-private-db/data')) {
    blockClearance('SANDBOX_REQUIRED');
}

require '/etc/freepbx.conf';

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    if ($db->query('SELECT @@datadir')->fetchColumn() !==
        '/run/dialup-private-db/data/') {
        blockClearance('NOT_PRIVATE_DATABASE');
    }

    if ((int)$db->query('SELECT @@skip_networking')->fetchColumn() !== 1) {
        blockClearance('NETWORKING_NOT_DISABLED');
    }

    echo "PASS: ISOLATED DATABASE VERIFIED\n";

    $locks = [];

    foreach ([
        '/run/dialup-scheduler.lock',
        '/run/dialup-worker-pool.lock'
    ] as $path) {
        if (!is_file($path) || is_link($path)) {
            blockClearance('INVALID_CUTOVER_LOCK');
        }

        $handle = fopen($path, 'c+');

        if (!$handle || !flock($handle, LOCK_EX | LOCK_NB)) {
            blockClearance('CUTOVER_LOCK_BUSY');
        }

        $locks[] = $handle;
    }

    $output = [];
    $rc = -1;

    exec(
        '/usr/bin/systemctl is-active --quiet '.
        'dialup-scheduler.service 2>&1',
        $output,
        $rc
    );

    if ($rc !== 3) {
        blockClearance('SCHEDULER_NOT_CONFIRMED_INACTIVE');
    }

    echo "PASS: EXCLUSIVE PRIVATE LOCKS HELD\n";

    if (
        !is_file($journal) ||
        is_link($journal) ||
        fileowner($journal) !== 0 ||
        (fileperms($journal) & 0077) !== 0 ||
        hash_file('sha256', $journal) !== $expectedHash
    ) {
        blockClearance('JOURNAL_INTEGRITY_MISMATCH');
    }

    $state = json_decode(file_get_contents($journal), true);

    if (
        !is_array($state) ||
        ($state['version'] ?? null) !== 23 ||
        ($state['cycle_id'] ?? null) !== $cycle ||
        ($state['phase'] ?? null) !== 'FIRST_WAVE_COLLECTING' ||
        ($state['manual_review_required'] ?? null) !== true ||
        ($state['reconciliation_required'] ?? null) !== true ||
        count($state['first_wave_assignments'] ?? []) !== 2 ||
        count($state['first_wave_call_ids'] ?? []) !== 0 ||
        count($state['second_wave_assignments'] ?? []) !== 0 ||
        count($state['second_wave_call_ids'] ?? []) !== 0
    ) {
        blockClearance('UNSUPPORTED_RECOVERY_SCOPE');
    }

    foreach (['first:0', 'first:1'] as $worker) {
        $record = $state['workers'][$worker] ?? [];

        if (
            ($record['state'] ?? null) !== 'exited' ||
            ($record['exit_code'] ?? null) !== 3 ||
            ($record['call_id'] ?? null) !== null
        ) {
            blockClearance('WORKER_RESULT_UNSAFE');
        }
    }

    echo "PASS: BOTH WORKERS GUARDED WITHOUT CALLS\n";

    $calls = (int)$db->query(
        'SELECT COUNT(*) FROM dialup_calls'
    )->fetchColumn();

    $inflight = (int)$db->query(
        "SELECT COUNT(*) FROM dialup_jobs ".
        "WHERE status IN ('reserved','calling')"
    )->fetchColumn();

    if ($calls !== 0 || $inflight !== 0) {
        blockClearance('ACTIVE_OR_UNRESOLVED_DATABASE_STATE');
    }

    echo "PASS: NO TEST CALLS OR INFLIGHT JOBS\n";

    $inspectorOutput = [];
    $inspectorRc = -1;

    exec(
        '/usr/bin/php '.
        '/opt/dialup/priority_cycle_recovery_inspector_v03_staged.php '.
        escapeshellarg($journal).' 2>&1',
        $inspectorOutput,
        $inspectorRc
    );

    if (
        $inspectorRc !== 2 ||
        !in_array(
            'RECOVERY_STATUS: ORPHANED_JOURNAL',
            $inspectorOutput,
            true
        ) ||
        in_array(
            'OWNER_PROCESS: POSSIBLY_ACTIVE',
            $inspectorOutput,
            true
        )
    ) {
        blockClearance('INSPECTOR_NOT_SAFE');
    }

    foreach ($inspectorOutput as $line) {
        if (
            strpos($line, 'WORKER: ') === 0 &&
            strpos($line, 'PROCESS=NOT_MATCHED') === false
        ) {
            blockClearance('WORKER_PROCESS_STILL_PRESENT');
        }
    }

    echo "PASS: OWNER AND WORKERS NOT ACTIVE\n";

    $reconOutput = [];
    $reconRc = -1;

    exec(
        '/usr/bin/php '.
        '/opt/dialup/priority_recovery_reconciliation_v02_staged.php '.
        escapeshellarg($journal).' 2>&1',
        $reconOutput,
        $reconRc
    );

    if (
        $reconRc !== 2 ||
        !in_array(
            'PASS: FIRST_WAVE_WORKER_CALL_BINDINGS',
            $reconOutput,
            true
        ) ||
        !in_array(
            'PASS: BOTH_WAVE_CALL_SCOPE_MATCHES_JOURNAL',
            $reconOutput,
            true
        ) ||
        !in_array(
            'RECOVERY_RECONCILIATION: MANUAL_REVIEW_REQUIRED',
            $reconOutput,
            true
        )
    ) {
        blockClearance('RECONCILIATION_NOT_VERIFIED');
    }

    echo "PASS: ORIGINAL RECONCILIATION VERIFIED\n";

    if (hash_file('sha256', $journal) !== $expectedHash) {
        blockClearance('JOURNAL_CHANGED_DURING_REVIEW');
    }

    $archiveDir = '/opt/dialup/recovery_archive_staged';

    if (is_link($archiveDir)) {
        blockClearance('ARCHIVE_DIRECTORY_UNSAFE');
    }

    if (!is_dir($archiveDir) &&
        !mkdir($archiveDir, 0700, false)) {
        blockClearance('ARCHIVE_CREATE_FAILED');
    }

    if ((fileperms($archiveDir) & 0077) !== 0) {
        blockClearance('ARCHIVE_PERMISSIONS_UNSAFE');
    }

    $archive = $archiveDir.'/'.$cycle.'-'.$expectedHash.'.json';

    if (file_exists($archive) || is_link($archive)) {
        blockClearance('ARCHIVE_ALREADY_EXISTS');
    }

    if (!rename($journal, $archive)) {
        blockClearance('ARCHIVE_RENAME_FAILED');
    }

    if (
        file_exists($journal) ||
        is_link($journal) ||
        hash_file('sha256', $archive) !== $expectedHash
    ) {
        blockClearance('ARCHIVE_VERIFICATION_FAILED');
    }

    echo "PASS: ORIGINAL JOURNAL ARCHIVED\n";
    echo "PASS: ARCHIVE HASH PRESERVED\n";
    echo "CLEARANCE_RESULT: ARCHIVED_SANDBOX_ONLY\n";
    echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO\n";

} catch (Throwable $e) {
    blockClearance('VERIFICATION_EXCEPTION: '.$e->getMessage());
}
