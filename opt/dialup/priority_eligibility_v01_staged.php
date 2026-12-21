<?php
// DIALUP_PRIORITY_ELIGIBILITY_V01
// PHP 7.4 / MariaDB 5.5
// Read-only diagnostics. No AMI, reservations or dispatch.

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

echo "=== STEP 268.50.680 ===\n";
echo "PRIORITY ELIGIBILITY V01 - READ ONLY\n";

$sql = "
SELECT
    q.queue_id,
    q.priority,
    q.max_active_calls AS queue_limit,
    g.enabled AS queue_enabled,
    m.is_managed,
    g.max_attempts_per_day,
    (
        SELECT COUNT(*)
        FROM dialup_operator_settings o
        WHERE o.queue_id = CAST(q.queue_id AS CHAR)
          AND o.enabled = 1
    ) AS enabled_operators,
    (
        SELECT COUNT(*)
        FROM dialup_jobs j
        WHERE j.group_id = q.queue_id
          AND j.status = 'pending'
          AND j.list_date = CURDATE()
          AND j.attempts_today < g.max_attempts_per_day
          AND (
              j.next_attempt_at IS NULL
              OR j.next_attempt_at <= NOW()
          )
    ) AS eligible_jobs,
    (
        SELECT COUNT(*)
        FROM dialup_calls c
        WHERE c.queue_id = q.queue_id
          AND (
              c.status NOT IN ('ended','failed')
              OR c.status IS NULL
          )
    ) AS active_calls,
    CASE
        WHEN g.start_day IS NOT NULL
         AND g.end_day IS NOT NULL
         AND g.start_time IS NOT NULL
         AND g.end_time IS NOT NULL
         AND WEEKDAY(NOW()) + 1
             BETWEEN g.start_day AND g.end_day
         AND CURTIME() >= g.start_time
         AND CURTIME() < g.end_time
        THEN 1 ELSE 0
    END AS within_schedule
FROM dialup_queue_dispatch_settings q
LEFT JOIN dialup_group_settings g
    ON g.group_id = q.queue_id
LEFT JOIN dialup_managed_queues m
    ON m.queue_id = q.queue_id
ORDER BY q.priority DESC, q.queue_id
";

$rows = $db->query($sql)->fetchAll();

foreach ($rows as $r) {
    $candidate =
        (int)$r['queue_enabled'] === 1 &&
        (int)$r['is_managed'] === 1 &&
        (int)$r['within_schedule'] === 1 &&
        (int)$r['enabled_operators'] > 0 &&
        (int)$r['eligible_jobs'] > 0 &&
        (int)$r['active_calls'] < (int)$r['queue_limit'];

    echo sprintf(
        "QUEUE=%d PRIORITY=%d JOBS=%d OPERATORS=%d ACTIVE=%d LIMIT=%d SCHEDULE=%d CANDIDATE=%s\n",
        $r['queue_id'],
        $r['priority'],
        $r['eligible_jobs'],
        $r['enabled_operators'],
        $r['active_calls'],
        $r['queue_limit'],
        $r['within_schedule'],
        $candidate ? 'YES' : 'NO'
    );
}

echo "NOTE: Candidate does not guarantee AMI operator availability.\n";
echo "NO DATABASE WRITES\n";
echo "NO CALLS INITIATED\n";
echo "=== CHECK COMPLETE ===\n";
