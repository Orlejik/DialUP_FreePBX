<?php
// DIALUP_PRIORITY_POSTWAVE_GATE_V01
// STAGED / PHP 7.4 / READ ONLY
// Validation only. Never authorizes Originate.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/priority_worker_parser_v02_staged.php';
require_once '/opt/dialup/priority_db_reconciliation_v01_staged.php';

function priorityPostwaveBlock(string $reason): void
{
    echo "GATE: BLOCKED\n";
    echo "REASON: $reason\n";
    exit(2);
}

echo "=== STEP 268.50.728 ===\n";
echo "POST-WAVE RECONCILIATION GATE V01\n";

if (count($argv) !== 2) {
    priorityPostwaveBlock('invalid_arguments');
}

$selfCheck = $argv[1] === '--self-check';

if (!$selfCheck && !is_file($argv[1])) {
    priorityPostwaveBlock('missing_manifest');
}

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

if ($selfCheck) {
    $manifest = [
        'cycle_id' => bin2hex(random_bytes(16)),
        'workers' => 5,
        'baseline_id' => null,
        'assignments' => [],
        'worker_results' => []
    ];
} else {
    $path = $argv[1];

    if (is_link($path) ||
        filesize($path) === false ||
        filesize($path) > 1048576) {
        priorityPostwaveBlock('invalid_manifest_file');
    }

    $manifest = json_decode(
        file_get_contents($path),
        true
    );

    if (!is_array($manifest)) {
        priorityPostwaveBlock('invalid_manifest_json');
    }
}

$cycle = $manifest['cycle_id'] ?? null;
$workers = $manifest['workers'] ?? null;
$baseline = $manifest['baseline_id'] ?? null;
$assignments = $manifest['assignments'] ?? null;
$outputs = $manifest['worker_results'] ?? null;

if (!is_string($cycle) ||
    !preg_match('/^[a-f0-9]{32}$/D', $cycle) ||
    !is_int($workers) ||
    $workers < 1 || $workers > 8 ||
    !is_array($assignments) ||
    !is_array($outputs)) {
    priorityPostwaveBlock('invalid_manifest_structure');
}

if (count($assignments) !== count($outputs)) {
    priorityPostwaveBlock('incomplete_worker_results');
}

$db->beginTransaction();

try {
    $settings = $db->query("
        SELECT parallel_enabled, max_workers, max_active_calls
        FROM dialup_dispatch_settings
        WHERE id = 1
    ")->fetch();

    if (!$settings ||
        (int)$settings['parallel_enabled'] !== 1 ||
        (int)$settings['max_workers'] !== $workers) {
        priorityPostwaveBlock('dispatch_configuration_mismatch');
    }

    $globalLimit = (int)$settings['max_active_calls'];

    if ($globalLimit < 1 || $globalLimit > 100) {
        priorityPostwaveBlock('invalid_global_limit');
    }

    if ($selfCheck) {
        $baseline = (int)$db->query("
            SELECT COALESCE(MAX(id), 0)
            FROM dialup_calls
        ")->fetchColumn();
    }

    if (!is_int($baseline) || $baseline < 0) {
        priorityPostwaveBlock('invalid_baseline');
    }

    $globalActive = (int)$db->query("
        SELECT COUNT(*)
        FROM dialup_calls
        WHERE status NOT IN ('ended','failed')
    ")->fetchColumn();

    $queueRows = $db->query("
        SELECT
            q.queue_id,
            q.max_active_calls,
            (
                SELECT COUNT(*)
                FROM dialup_calls c
                WHERE c.queue_id = q.queue_id
                  AND c.status NOT IN ('ended','failed')
            ) AS active_calls
        FROM dialup_queue_dispatch_settings q
    ")->fetchAll();

    $queueActiveTotal = 0;
    $queueIds = [];

    foreach ($queueRows as $row) {
        $queueId = (int)$row['queue_id'];
        $active = (int)$row['active_calls'];
        $limit = (int)$row['max_active_calls'];

        if (isset($queueIds[$queueId]) ||
            $limit < 1 || $limit > 100 ||
            $active > $limit) {
            priorityPostwaveBlock('queue_snapshot_invalid');
        }

        $queueIds[$queueId] = true;
        $queueActiveTotal += $active;
    }

    if ($queueActiveTotal !== $globalActive ||
        $globalActive > $globalLimit) {
        priorityPostwaveBlock('active_call_count_mismatch');
    }

    $parsed = [];

    foreach ($assignments as $worker => $queue) {
        $workerId = filter_var(
            $worker,
            FILTER_VALIDATE_INT
        );

        if ($workerId === false ||
            $workerId < 0 ||
            $workerId >= $workers ||
            !is_int($queue) ||
            !isset($queueIds[$queue]) ||
            !isset($outputs[$worker]) ||
            !is_array($outputs[$worker]) ||
            !is_string($outputs[$worker]['output'] ?? null) ||
            !is_int($outputs[$worker]['exit_code'] ?? null)) {
            priorityPostwaveBlock('invalid_worker_identity');
        }

        $result = dialupParseWorkerFinalV02(
            $outputs[$worker]['output'],
            $outputs[$worker]['exit_code'],
            $cycle,
            $workerId,
            $workers,
            $queue
        );

        if ($result['status'] === 'UNKNOWN' ||
            $result['status'] === 'TERMINAL_FAILURE') {
            priorityPostwaveBlock(
                'unsafe_worker_result_' . $workerId
            );
        }

        $parsed[$workerId] = $result;
    }

    foreach ($outputs as $worker => $_) {
        if (!array_key_exists($worker, $assignments)) {
            priorityPostwaveBlock('unexpected_worker_result');
        }
    }

    $newCalls = dialupReadPriorityCallSnapshot(
        $db,
        $baseline
    );

    $reconciliation = dialupReconcilePriorityCalls(
        $assignments,
        $parsed,
        $newCalls,
        $baseline,
        $workers
    );

    if (!$reconciliation['allowed']) {
        priorityPostwaveBlock(
            'db_' . $reconciliation['reason']
        );
    }

    $db->rollBack();

    echo "GATE: VERIFIED\n";
    echo "CYCLE: $cycle\n";
    echo "BASELINE_CALL_ID: $baseline\n";
    echo "WORKERS_VERIFIED: " . count($parsed) . "\n";
    echo "CALLS_VERIFIED: " .
        $reconciliation['verified_calls'] . "\n";
    echo "GLOBAL_ACTIVE: $globalActive\n";
    echo "GLOBAL_LIMIT: $globalLimit\n";
    echo "SECOND_WAVE_AUTHORIZED: NO\n";
    echo "REASON: STAGED verification only\n";
    echo "DATABASE_WRITES: NONE\n";
    echo "AMI_ORIGINATE: NOT EXECUTED\n";
    echo "PRODUCTION: UNCHANGED\n";
    echo "=== STEP 268.50.728 COMPLETE ===\n";

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    priorityPostwaveBlock('database_or_validation_error');
}
