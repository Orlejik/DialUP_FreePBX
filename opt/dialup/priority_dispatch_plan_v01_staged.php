<?php
// DIALUP_PRIORITY_DISPATCH_PLAN_V01
// PHP 7.4 / MariaDB 5.5
// STAGED - READ ONLY - NO DISPATCH

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once '/etc/freepbx.conf';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'asterisk') {
    throw new RuntimeException('Unexpected database');
}

echo "=== STEP 268.50.684 ===\n";
echo "PRIORITY DISPATCH PLAN V01 - STAGED\n";
echo "MODE: READ ONLY\n";

$config = $db->query("
    SELECT parallel_enabled, max_workers, max_active_calls
    FROM dialup_dispatch_settings
    WHERE id = 1
")->fetch();

if (!$config) {
    throw new RuntimeException('Dispatch settings missing');
}

$workers = (int)$config['max_workers'];
$globalLimit = (int)$config['max_active_calls'];

if ($workers < 1 || $workers > 8 ||
    $globalLimit < 1 || $globalLimit > 100) {
    throw new RuntimeException('Invalid dispatch settings');
}

$active = (int)$db->query("
    SELECT COUNT(*)
    FROM dialup_calls
    WHERE status NOT IN ('ended','failed')
       OR status IS NULL
")->fetchColumn();

$free = max(0, $globalLimit - $active);

echo "PARALLEL_ENABLED: {$config['parallel_enabled']}\n";
echo "WORKERS: $workers\n";
echo "GLOBAL_LIMIT: $globalLimit\n";
echo "ACTIVE_CALLS: $active\n";
echo "FREE_SLOTS: $free\n";

$sql = "
    SELECT
        q.queue_id,
        q.priority,
        q.max_active_calls AS queue_limit,
        g.enabled AS queue_enabled,
        m.is_managed,
        g.start_day,
        g.end_day,
        g.start_time,
        g.end_time,
        g.max_attempts_per_day,
        (
            SELECT COUNT(*)
            FROM dialup_operator_settings o
            WHERE o.queue_id = CAST(q.queue_id AS CHAR)
              AND o.enabled = 1
        ) AS enabled_operators,
        (
            SELECT COUNT(*)
            FROM dialup_calls c
            WHERE c.queue_id = q.queue_id
              AND (
                  c.status NOT IN ('ended','failed')
                  OR c.status IS NULL
              )
        ) AS active_calls
    FROM dialup_queue_dispatch_settings q
    LEFT JOIN dialup_group_settings g
        ON g.group_id = q.queue_id
    LEFT JOIN dialup_managed_queues m
        ON m.queue_id = q.queue_id
    ORDER BY q.priority DESC, q.queue_id
";

$queues = $db->query($sql)->fetchAll();

$jobStmt = $db->prepare("
    SELECT MOD(j.id, ?) AS worker_id, COUNT(*) AS jobs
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

$allocated = 0;

foreach ($queues as $q) {
    $queue = (int)$q['queue_id'];
    $priority = (int)$q['priority'];
    $limit = (int)$q['queue_limit'];
    $queueActive = (int)$q['active_calls'];

    $schedule = $db->prepare("
        SELECT CASE
            WHEN WEEKDAY(NOW()) + 1 BETWEEN ? AND ?
             AND CURTIME() >= ?
             AND CURTIME() < ?
            THEN 1 ELSE 0 END
    ");

    $schedule->execute([
        $q['start_day'],
        $q['end_day'],
        $q['start_time'],
        $q['end_time']
    ]);

    $withinSchedule = (int)$schedule->fetchColumn() === 1;

    $jobStmt->execute([
        $workers,
        $queue,
        (int)$q['max_attempts_per_day'],
        $workers
    ]);

    $distribution = array_fill(0, $workers, 0);

    foreach ($jobStmt->fetchAll() as $r) {
        $distribution[(int)$r['worker_id']] =
            (int)$r['jobs'];
    }

    $jobs = array_sum($distribution);
    $workersWithJobs = count(array_filter($distribution));

    $candidate =
        (int)$q['queue_enabled'] === 1 &&
        (int)$q['is_managed'] === 1 &&
        $withinSchedule &&
        (int)$q['enabled_operators'] > 0 &&
        $jobs > 0 &&
        $queueActive < $limit;

    $capacity = $candidate
        ? min(
            $jobs,
            $workersWithJobs,
            (int)$q['enabled_operators'],
            max(0, $limit - $queueActive),
            max(0, $free - $allocated)
        )
        : 0;

    $allocated += $capacity;

    echo sprintf(
        "QUEUE=%d PRIORITY=%d JOBS=%d WORKERS_WITH_JOBS=%d ACTIVE=%d LIMIT=%d CANDIDATE=%s PLANNED=%d\n",
        $queue,
        $priority,
        $jobs,
        $workersWithJobs,
        $queueActive,
        $limit,
        $candidate ? 'YES' : 'NO',
        $capacity
    );

    echo "  DISTRIBUTION: " .
        json_encode($distribution) . "\n";
}

echo "TOTAL_PLANNED: $allocated\n";
echo "UNALLOCATED_SLOTS: " . max(0, $free - $allocated) . "\n";
echo "NOTE: Planning is approximate; AMI availability not checked.\n";
echo "NOTE: This is not an admission authorization.\n";
echo "PRODUCTION UNCHANGED\n";
echo "NO DATABASE WRITES\n";
echo "NO CALLS INITIATED\n";
echo "=== CHECK COMPLETE ===\n";
