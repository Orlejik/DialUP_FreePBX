<?php

// Dial Up Scheduler v0.2 - READ ONLY
// PHP 7.4 compatible. No Originate. No DB writes.

if (
    PHP_SAPI !== 'cli' ||
    count($argv) !== 2 ||
    $argv[1] !== '--dry-run'
) {
    fwrite(STDERR, "Usage: php engine_v02.php --dry-run\n");
    exit(1);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';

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

echo "DIAL UP SCHEDULER v0.2 - DRY RUN\n";
echo "Server time: " . $now->format('Y-m-d H:i:s P') . "\n\n";

$sql = "
    SELECT
        j.id,
        j.group_id,
        j.event_id,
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

$operatorStmt = $db->prepare("
    SELECT extension
    FROM dialup_operator_settings
    WHERE queue_id = ?
      AND enabled = 1
");

$ami = null;
$queueCache = [];

foreach ($jobs as $job) {
    $reasons = [];
    $queue = (string)$job['group_id'];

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
        $job['end_day'] === null ||
        $day < (int)$job['start_day'] ||
        $day > (int)$job['end_day']
    ) {
        $reasons[] = 'outside allowed weekdays';
    }

    if (
        $job['start_time'] === null ||
        $job['end_time'] === null ||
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

    echo "Job #{$job['id']} | Queue {$queue} | Event {$job['event_id']}\n";

    if ($reasons) {
        echo "  BLOCKED: " . implode('; ', $reasons) . "\n";
        continue;
    }

    if (!array_key_exists($queue, $queueCache)) {
        try {
            $operatorStmt->execute([$queue]);
            $enabled = [];

            foreach ($operatorStmt->fetchAll() as $row) {
                $enabled[(string)$row['extension']] = true;
            }

            if (!$enabled) {
                throw new RuntimeException('No enabled operators');
            }

            if ($ami === null) {
                $ami = new DialupAmiClient();
            }

            $members = $ami->queueStatus($queue);
            $available = [];

            foreach ($members as $member) {
                $location = (string)($member['Location'] ?? '');

                if (!preg_match(
                    '~^Local/([0-9]+)@from-queue/n$~D',
                    $location,
                    $matches
                )) {
                    continue;
                }

                $extension = $matches[1];

                if (!isset($enabled[$extension])) {
                    continue;
                }

                if (
                    !isset(
                        $member['Status'],
                        $member['InCall'],
                        $member['Paused']
                    ) ||
                    (int)$member['Status'] !== 1 ||
                    (int)$member['InCall'] !== 0 ||
                    (int)$member['Paused'] !== 0
                ) {
                    continue;
                }

                $state = $ami->extensionState($extension);

                if (
                    isset($state['Status']) &&
                    (string)$state['Status'] === '0'
                ) {
                    $available[] = $extension;
                }
            }

            $queueCache[$queue] = [
                'available' => array_values(array_unique($available)),
                'error' => null
            ];

        } catch (Throwable $e) {
            error_log(
                'Dial Up Scheduler AMI error, queue ' .
                $queue . ': ' . $e->getMessage()
            );

            $queueCache[$queue] = [
                'available' => [],
                'error' => 'AMI availability check failed'
            ];

            if ($ami !== null) {
                $ami->close();
                $ami = null;
            }
        }
    }

    $result = $queueCache[$queue];

    if ($result['error'] !== null) {
        echo "  BLOCKED: {$result['error']}\n";
    } elseif (!$result['available']) {
        echo "  BLOCKED: no available Dial Up operators\n";
    } else {
        echo "  AMI ELIGIBLE: " .
            implode(', ', $result['available']) . "\n";
        echo "  DRY RUN: no call initiated\n";
    }
}

if ($ami !== null) {
    $ami->close();
}

echo "\nJobs checked: " . count($jobs) . "\n";
echo "DRY RUN COMPLETE - NO CHANGES MADE\n";
