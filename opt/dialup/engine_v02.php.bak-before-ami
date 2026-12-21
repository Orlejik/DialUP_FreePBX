<?php

// Dial Up Engine - Scheduler Dry Run v0.1
// PHP 7.4 compatible. Read-only. No AMI Originate.

if (PHP_SAPI !== 'cli' || !in_array('--dry-run', $argv, true)) {
    fwrite(STDERR, "Usage: php engine.php --dry-run\n");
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

$now = new DateTimeImmutable();
$today = $now->format('Y-m-d');
$day = (int)$now->format('N');
$time = $now->format('H:i:s');

echo "DIAL UP SCHEDULER - DRY RUN\n";
echo "Server time: " . $now->format('Y-m-d H:i:s P') . "\n\n";

$sql = "
    SELECT
        j.id,
        j.group_id,
        j.event_id,
        j.phone,
        j.list_date,
        j.status,
        j.attempts_today,
        j.next_attempt_at,
        mq.is_managed,
        gs.enabled AS queue_enabled,
        gs.max_attempts_per_day,
        gs.start_time,
        gs.end_time,
        gs.start_day,
        gs.end_day,
        (
            SELECT COUNT(*)
            FROM dialup_operator_settings os
            WHERE os.queue_id = CAST(j.group_id AS CHAR)
              AND os.enabled = 1
        ) AS enabled_operators
    FROM dialup_jobs j
    LEFT JOIN dialup_managed_queues mq
        ON mq.queue_id = j.group_id
    LEFT JOIN dialup_group_settings gs
        ON gs.group_id = j.group_id
    WHERE j.status IN ('pending', 'failed')
    ORDER BY j.id
    LIMIT 100
";

$jobs = $db->query($sql)->fetchAll();

foreach ($jobs as $job) {
    $reasons = [];

    if ((int)$job['is_managed'] !== 1) {
        $reasons[] = 'queue not managed';
    }

    if ((int)$job['queue_enabled'] !== 1) {
        $reasons[] = 'queue disabled';
    }

    if ($job['list_date'] !== $today) {
        $reasons[] = 'job date differs from today';
    }

    if (
        $job['start_day'] === null ||
        $day < (int)$job['start_day'] ||
        $day > (int)$job['end_day']
    ) {
        $reasons[] = 'outside allowed weekdays';
    }

    if (
        $job['start_time'] === null ||
        $time < $job['start_time'] ||
        $time >= $job['end_time']
    ) {
        $reasons[] = 'outside calling hours';
    }

    if (
        $job['max_attempts_per_day'] === null ||
        (int)$job['attempts_today'] >= (int)$job['max_attempts_per_day']
    ) {
        $reasons[] = 'daily attempts limit reached';
    }

    if (
        $job['next_attempt_at'] !== null &&
        $job['next_attempt_at'] > $now->format('Y-m-d H:i:s')
    ) {
        $reasons[] = 'retry time not reached';
    }

    if ((int)$job['enabled_operators'] === 0) {
        $reasons[] = 'no enabled operators';
    }

    echo "Job #{$job['id']} | Queue {$job['group_id']} | Event {$job['event_id']}\n";

    if ($reasons) {
        echo "  BLOCKED: " . implode('; ', $reasons) . "\n";
    } else {
        echo "  CONFIG ELIGIBLE - AMI availability not checked\n";
    }
}

echo "\nJobs checked: " . count($jobs) . "\n";
echo "DRY RUN COMPLETE - NO CHANGES MADE\n";
