<?php
// DIALUP_PRIORITY_WAVE_PRECHECK_V01
// STAGED / PHP 7.4 / READ ONLY
// No Worker execution, AMI Originate or DB writes.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

echo "=== STEP 268.50.725 ===\n";
echo "INTEGRATED WAVE PRECHECK V01\n";

$files = [
    '/opt/dialup/priority_planner_v07_staged.php'
        => 'e1ad388b50628ecc683afb01414728cd566fc5fb85411b81f9a3992f5a0d9ea8',
    '/opt/dialup/priority_wave_coordinator_v01_staged.php'
        => '986538bff4782d2e66debd5c14a9f51e82e42d97c6da2db53357bf2a474cd665',
    '/opt/dialup/priority_live_snapshot_v01_staged.php'
        => 'acfbbc046f8fab94092a0b45fd055898a976a4e2b1a2a496714f40502514d390'
];

foreach ($files as $path => $hash) {
    if (!is_file($path) || hash_file('sha256', $path) !== $hash) {
        exit("BLOCKED: Dependency mismatch: $path\n");
    }
}

echo "PASS: DEPENDENCIES\n";

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/priority_plan_transport_v01_staged.php';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

// Planner may inspect AMI. It never executes Originate.
$output = [];
$rc = 1;

exec(
    '/usr/bin/php /opt/dialup/priority_planner_v07_staged.php 2>&1',
    $output,
    $rc
);

if ($rc !== 0) {
    exit("BLOCKED: Planner failed\n");
}

$plan = json_decode(implode("\n", $output), true);

if (!is_array($plan)) {
    exit("BLOCKED: Invalid planner JSON\n");
}

$db->beginTransaction();

try {
    $settings = $db->query("
        SELECT parallel_enabled, max_workers, max_active_calls
        FROM dialup_dispatch_settings WHERE id=1
    ")->fetch();

    if (!$settings ||
        (int)$settings['parallel_enabled'] !== 1) {
        throw new RuntimeException('Parallel mode unavailable');
    }

    $workers = (int)$settings['max_workers'];
    $limit = (int)$settings['max_active_calls'];

    $validation = dialupValidatePriorityPlan(
        $plan,
        (string)($plan['cycle_id'] ?? ''),
        $workers,
        $limit,
        time()
    );

    if (!$validation['valid']) {
        throw new RuntimeException(
            'Invalid plan: '.$validation['reason']
        );
    }

    $baseline = (int)$db->query("
        SELECT COALESCE(MAX(id),0) FROM dialup_calls
    ")->fetchColumn();

    $active = (int)$db->query("
        SELECT COUNT(*) FROM dialup_calls
        WHERE status NOT IN ('ended','failed')
    ")->fetchColumn();

    $queueCounts = $db->query("
        SELECT
            q.queue_id,
            q.max_active_calls,
            (
                SELECT COUNT(*)
                FROM dialup_calls c
                WHERE c.queue_id=q.queue_id
                  AND c.status NOT IN ('ended','failed')
            ) AS active
        FROM dialup_queue_dispatch_settings q
    ")->fetchAll();

    $total = 0;

    foreach ($queueCounts as $q) {
        $queueActive = (int)$q['active'];
        $queueLimit = (int)$q['max_active_calls'];

        if ($queueActive > $queueLimit ||
            $queueLimit < 1) {
            throw new RuntimeException('Queue limit inconsistency');
        }

        $total += $queueActive;
    }

    if ($total !== $active || $active > $limit) {
        throw new RuntimeException('Active call inconsistency');
    }

    $db->rollBack();

    $assignments = $plan['assignments'];

    echo "PASS: PLAN VALIDATION\n";
    echo "PASS: DATABASE SNAPSHOT\n";
    echo "CYCLE: ".$plan['cycle_id']."\n";
    echo "BASELINE_CALL_ID: $baseline\n";
    echo "GLOBAL_ACTIVE: $active\n";
    echo "GLOBAL_FREE: ".($limit-$active)."\n";
    echo "ASSIGNMENTS: ".json_encode($assignments)."\n";

    if ($assignments) {
        echo "EXECUTION: BLOCKED\n";
        echo "REASON: No verified first-wave execution context\n";
    } else {
        echo "EXECUTION: SKIPPED\n";
        echo "REASON: No eligible Worker assignments\n";
    }

    echo "WORKERS EXECUTED: NO\n";
    echo "ORIGINATE: NOT EXECUTED\n";
    echo "DATABASE WRITES: NONE\n";
    echo "PRODUCTION: UNCHANGED\n";
    echo "=== CHECK COMPLETE ===\n";

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    fwrite(STDERR, "BLOCKED: ".$e->getMessage()."\n");
    exit(1);
}
