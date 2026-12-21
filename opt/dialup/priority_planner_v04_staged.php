<?php
// DIALUP_REAL_DATA_PRIORITY_PLANNER_V04
// STAGED / READ ONLY / PHP 7.4

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/priority_dispatch_plan_v03_staged.php';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

$config = $db->query("
    SELECT parallel_enabled, max_workers, max_active_calls
    FROM dialup_dispatch_settings
    WHERE id = 1
")->fetch();

if (!$config ||
    (int)$config['parallel_enabled'] !== 1) {
    exit("BLOCKED: Parallel dispatch unavailable\n");
}

$workers = (int)$config['max_workers'];
$globalLimit = (int)$config['max_active_calls'];

if ($workers < 1 || $workers > 8 ||
    $globalLimit < 1 || $globalLimit > 100) {
    exit("BLOCKED: Invalid dispatch configuration\n");
}

$active = (int)$db->query("
    SELECT COUNT(*)
    FROM dialup_calls
    WHERE status NOT IN ('ended', 'failed')
")->fetchColumn();

$free = max(0, $globalLimit - $active);

$queues = $db->query("
    SELECT
        q.queue_id,
        q.priority,
        q.max_active_calls,
        g.enabled,
        g.max_attempts_per_day,
        g.start_day,
        g.end_day,
        g.start_time,
        g.end_time,
        m.is_managed
    FROM dialup_queue_dispatch_settings q
    JOIN dialup_group_settings g
        ON g.group_id = q.queue_id
    JOIN dialup_managed_queues m
        ON m.queue_id = q.queue_id
    ORDER BY q.priority DESC, q.queue_id
")->fetchAll();

$jobStmt = $db->prepare("
    SELECT MOD(j.id, ?) AS worker_id, COUNT(*) AS total
    FROM dialup_jobs j
    WHERE j.group_id = ?
      AND j.status = 'pending'
      AND j.list_date = CURDATE()
      AND j.attempts_today < ?
      AND (
          j.next_attempt_at IS NULL
          OR j.next_attempt_at <= NOW()
      )
    GROUP BY MOD(j.id, ?)
");

$operatorStmt = $db->prepare("
    SELECT COUNT(DISTINCT o.extension)
    FROM dialup_operator_settings o
    LEFT JOIN dialup_operator_state s
        ON s.extension = o.extension
    WHERE o.queue_id = ?
      AND o.enabled = 1
      AND s.extension IS NULL
");

$activeStmt = $db->prepare("
    SELECT COUNT(*)
    FROM dialup_calls
    WHERE queue_id = ?
      AND status NOT IN ('ended', 'failed')
");

$prepared = [];

$now = $db->query("
    SELECT WEEKDAY(NOW()) + 1 AS day_no,
           CURTIME() AS db_time
")->fetch();

foreach ($queues as $q) {
    $id = (int)$q['queue_id'];

    $jobStmt->execute([
        $workers,
        $id,
        (int)$q['max_attempts_per_day'],
        $workers
    ]);

    $distribution = array_fill(0, $workers, 0);

    foreach ($jobStmt->fetchAll() as $row) {
        $distribution[(int)$row['worker_id']] =
            (int)$row['total'];
    }

    $operatorStmt->execute([(string)$id]);
    $operators = (int)$operatorStmt->fetchColumn();

    $activeStmt->execute([$id]);
    $queueActive = (int)$activeStmt->fetchColumn();

    $schedule =
        (int)$now['day_no'] >= (int)$q['start_day'] &&
        (int)$now['day_no'] <= (int)$q['end_day'] &&
        $now['db_time'] >= $q['start_time'] &&
        $now['db_time'] < $q['end_time'];

    $prepared[] = [
        'queue_id' => $id,
        'priority' => (int)$q['priority'],
        'enabled' => (int)$q['enabled'] === 1,
        'managed' => (int)$q['is_managed'] === 1,
        'schedule' => $schedule,
        'jobs' => array_sum($distribution),
        'operators' => $operators,
        'limit' => (int)$q['max_active_calls'],
        'active' => $queueActive,
        'worker_jobs' => $distribution
    ];
}

$plan = dialupBuildWorkerDispatchPlan(
    $prepared,
    $workers,
    $free
);

echo "=== STEP 268.50.697 ===\n";
echo "REAL DATA PRIORITY PLAN V04 - READ ONLY\n";
echo "WORKERS: $workers\n";
echo "GLOBAL_LIMIT: $globalLimit\n";
echo "ACTIVE_CALLS: $active\n";
echo "FREE_SLOTS: $free\n";

foreach ($prepared as $q) {
    echo sprintf(
        "QUEUE=%d PRIORITY=%d ENABLED=%d JOBS=%d FREE_OPERATORS_DB=%d ACTIVE=%d LIMIT=%d SCHEDULE=%d DISTRIBUTION=%s\n",
        $q['queue_id'],
        $q['priority'],
        $q['enabled'] ? 1 : 0,
        $q['jobs'],
        $q['operators'],
        $q['active'],
        $q['limit'],
        $q['schedule'] ? 1 : 0,
        json_encode($q['worker_jobs'])
    );
}

echo "WORKER_ASSIGNMENTS: " .
    json_encode($plan['worker_queue']) . "\n";

echo "QUEUE_SLOTS: " .
    json_encode($plan['queue_slots']) . "\n";

echo "TOTAL_PLANNED: {$plan['planned']}\n";
echo "UNALLOCATED: {$plan['unallocated']}\n";
echo "AMI_AVAILABILITY: NOT VERIFIED\n";
echo "RETRY_HISTORY: NOT FULLY VERIFIED\n";
echo "PLAN: INFORMATIONAL ONLY\n";
echo "DATABASE_WRITES: NONE\n";
echo "CALLS_INITIATED: NONE\n";
echo "PRODUCTION: UNCHANGED\n";
echo "=== CHECK COMPLETE ===\n";
