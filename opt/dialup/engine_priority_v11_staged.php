<?php

// PRIORITY_INTEGRATED_PREVIEW_V01
// Explicit read-only entrypoint; never reaches Originate.
if (PHP_SAPI === 'cli' &&
    isset($argv[1]) &&
    $argv[1] === '--priority-preview') {

    if (count($argv) !== 5 ||
        !preg_match('/^([0-7])\/([1-8])$/D', $argv[2], $m) ||
        (int)$m[1] >= (int)$m[2]) {
        fwrite(STDERR, "PREVIEW BLOCKED: Invalid arguments\n"); exit(3);
    }

    $index = (int)$m[1];
    $workers = (int)$m[2];
    $cycle = $argv[3];
    $path = $argv[4];

    require_once '/opt/dialup/priority_plan_transport_v01_staged.php';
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

    $cfg = $db->query("
        SELECT parallel_enabled,max_workers,max_active_calls
        FROM dialup_dispatch_settings WHERE id=1
    ")->fetch();

    if (!$cfg ||
        (int)$cfg['parallel_enabled'] !== 1 ||
        (int)$cfg['max_workers'] !== $workers) {
        fwrite(STDERR, "PREVIEW BLOCKED: Configuration mismatch\n"); exit(3);
    }

    $check = dialupReadPriorityPlan(
        $path, $cycle, $workers,
        (int)$cfg['max_active_calls'], time()
    );

    if (!$check['valid']) {
        fwrite(STDERR, "PREVIEW BLOCKED: ".$check['reason']."\n"); exit(3);
    }

    $assignments = $check['plan']['assignments'];

    if (!array_key_exists($index, $assignments)) {
        echo "WORKER $index: NO_ASSIGNMENT\n";
        exit(0);
    }

    $queue = (int)$assignments[$index];

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM dialup_jobs j
        JOIN dialup_group_settings gs
          ON gs.group_id=j.group_id
        JOIN dialup_managed_queues mq
          ON mq.queue_id=j.group_id
        WHERE j.group_id=?
          AND MOD(j.id,?)=?
          AND j.status='pending'
          AND j.list_date=CURDATE()
          AND j.attempts_today < gs.max_attempts_per_day
          AND (j.next_attempt_at IS NULL
               OR j.next_attempt_at <= NOW())
          AND gs.enabled=1
          AND mq.is_managed=1
    ");

    $stmt->execute([$queue, $workers, $index]);

    echo "WORKER $index: QUEUE $queue; MATCHING_JOBS=".
        (int)$stmt->fetchColumn()."\n";
    exit(0);
}

// Dial Up Scheduler v0.2 - READ ONLY
// PHP 7.4 compatible. No Originate. No DB writes.

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$dryRun = count($argv) === 2 && $argv[1] === '--dry-run';
// DIALUP_WORKER_MODE_V01
// Workers partition Jobs deterministically.
// Disabled unless explicitly enabled in dispatch settings.
$workerMatch = [];

$workerMode = count($argv) === 3
    && $argv[1] === '--execute-worker'
    && preg_match(
        '/^([0-7])\/([1-8])$/D',
        $argv[2],
        $workerMatch
    )
    && (int)$workerMatch[1] < (int)$workerMatch[2];

$workerIndex = $workerMode ? (int)$workerMatch[1] : 0;
$workerCount = $workerMode ? (int)$workerMatch[2] : 1;

$executeOne = (
    count($argv) === 2 &&
    $argv[1] === '--execute-one'
) || $workerMode;
$cleanupWrapup = count($argv) === 2 && $argv[1] === '--cleanup-wrapup';

$executeLive = count($argv) === 5 &&
    $argv[4] === '--execute';

$liveTest = (count($argv) === 4 || $executeLive) &&
    $argv[1] === '--live-test' &&
    preg_match('/^--job-id=([1-9][0-9]*)$/D', $argv[2], $jobMatch) &&
    preg_match('/^--phone=([0-9]{5,20})$/D', $argv[3], $phoneMatch);

if (!$dryRun && !$executeOne && !$liveTest && !$cleanupWrapup) {
    fwrite(
        STDERR,
        "Usage: php engine_v03.php --dry-run\n" .
        "   or: php engine_v03.php --live-test --job-id=ID --phone=NUMBER\n"
    );
    exit(1);
}

// Never originate unless the Multi-Queue Listener is healthy.
if ($executeOne) {
    require_once '/opt/dialup/listener_heartbeat_v01.php';

    if (!dialupIsListenerReady()) {
        fwrite(
            STDERR,
            "EXECUTE-ONE BLOCKED: Multi-Queue Listener not ready\n"
        );
        exit(1);
    }
}

$testJobId = $liveTest ? (int)$jobMatch[1] : null;
$testPhone = $liveTest ? $phoneMatch[1] : null;

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ami_client.php';
require_once '/opt/dialup/reservation.php';
require_once '/opt/dialup/call_lifecycle.php';
require_once '/opt/dialup/live_test.php';

$db = new PDO(
    'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
    $amp_conf['AMPDBUSER'],
    $amp_conf['AMPDBPASS'],
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]
);

// Verify worker configuration before any dispatch.
if ($workerMode) {
    $stmt = $db->query("
        SELECT parallel_enabled, max_workers
        FROM dialup_dispatch_settings
        WHERE id = 1
    ");

    $dispatchConfig = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$dispatchConfig ||
        (int)$dispatchConfig['parallel_enabled'] !== 1 ||
        (int)$dispatchConfig['max_workers'] !== $workerCount) {
        fwrite(
            STDERR,
            "WORKER BLOCKED: Parallel mode disabled or configuration mismatch\n"
        );
        exit(2);
    }
}
// PRIORITY_DISPATCH_V06_STAGED
$priorityQueueSql = '';

if ($workerMode) {
    $cycle = getenv('DIALUP_PRIORITY_CYCLE');
    $planFile = getenv('DIALUP_PRIORITY_FILE');

    if ($cycle === false || $planFile === false) {
        fwrite(STDERR, "PRIORITY BLOCKED: Missing plan context\n");
        exit(2);
    }

    require_once '/opt/dialup/priority_plan_transport_v01_staged.php';

    $settings = $db->query("
        SELECT max_active_calls
        FROM dialup_dispatch_settings
        WHERE id = 1
    ")->fetch(PDO::FETCH_ASSOC);

    if (!$settings) {
        exit(2);
    }

    $checked = dialupReadPriorityPlan(
        $planFile,
        $cycle,
        $workerCount,
        (int)$settings['max_active_calls'],
        time()
    );

    if (!$checked['valid']) {
        fwrite(
            STDERR,
            'PRIORITY BLOCKED: '.$checked['reason'].PHP_EOL
        );
        exit(2);
    }

    $assignments = $checked['plan']['assignments'];

    if (!array_key_exists($workerIndex, $assignments)) {
        echo "PRIORITY: No assignment for Worker $workerIndex\n";
        exit(0);
    }

    $assignedQueue = (int)$assignments[$workerIndex];

    if ($assignedQueue <= 0) {
        exit(2);
    }

    $priorityQueueSql = 'AND j.group_id = '.$assignedQueue;
}

// STAGED SAFETY: no execution permitted.
if ($executeOne || $executeLive) {
    fwrite(STDERR, "STAGED SAFETY: Originate disabled\n");
    exit(3);
}

if ($cleanupWrapup) {
    $db->exec("SET SESSION innodb_lock_wait_timeout = 3");
    $released = dialupReleaseExpiredWrapup($db);
    echo "Expired wrapup reservations released: {$released}\n";
    exit(0);
}
// Validate the explicitly selected live-test job.
// This block does not reserve the job or initiate calls.
if ($liveTest) {
    $stmt = $db->prepare("
        SELECT id, group_id, event_id, phone, list_date, status
        FROM dialup_jobs
        WHERE id = ?
    ");
    $stmt->execute([$testJobId]);
    $testJob = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$testJob) {
        fwrite(STDERR, "LIVE TEST BLOCKED: job not found\n");
        exit(1);
    }

    if ((string)$testJob['phone'] !== (string)$testPhone) {
        fwrite(STDERR, "LIVE TEST BLOCKED: phone mismatch\n");
        exit(1);
    }

    if ($testJob['status'] !== 'pending') {
        fwrite(STDERR, "LIVE TEST BLOCKED: job is not pending\n");
        exit(1);
    }

    echo "LIVE TEST JOB VALIDATED: #{$testJob['id']}\n";
    echo "Queue: {$testJob['group_id']}\n";
    echo "Phone: {$testJob['phone']}\n";
    // Validate queue eligibility before AMI operator selection.
    $stmt = $db->prepare("
        SELECT
            gs.enabled,
            gs.start_day,
            gs.end_day,
            gs.start_time,
            gs.end_time,
            mq.is_managed,
            CURDATE() AS today,
            WEEKDAY(NOW()) + 1 AS weekday,
            CURTIME() AS db_time
        FROM dialup_group_settings gs
        LEFT JOIN dialup_managed_queues mq
            ON mq.queue_id = gs.group_id
        WHERE gs.group_id = ?
    ");
    $stmt->execute([(int)$testJob['group_id']]);
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$settings ||
        (int)$settings['enabled'] !== 1 ||
        (int)$settings['is_managed'] !== 1) {
        fwrite(STDERR, "LIVE TEST BLOCKED: queue disabled or unmanaged\n");
        exit(1);
    }

    if ($testJob['list_date'] !== $settings['today']) {
        fwrite(STDERR, "LIVE TEST BLOCKED: job date mismatch\n");
        exit(1);
    }

    if (
        $settings['start_day'] === null ||
        $settings['end_day'] === null ||
        $settings['start_time'] === null ||
        $settings['end_time'] === null ||
        (int)$settings['weekday'] < (int)$settings['start_day'] ||
        (int)$settings['weekday'] > (int)$settings['end_day'] ||
        $settings['db_time'] < $settings['start_time'] ||
        $settings['db_time'] >= $settings['end_time']
    ) {
        fwrite(STDERR, "LIVE TEST BLOCKED: outside calling schedule\n");
        exit(1);
    }
    // Find an enabled and available operator for this queue.
    $queue = (string)$testJob['group_id'];

    $stmt = $db->prepare("
        SELECT extension
        FROM dialup_operator_settings
        WHERE queue_id = ?
          AND enabled = 1
    ");
    $stmt->execute([$queue]);

    $enabledOperators = [];
    foreach ($stmt->fetchAll() as $row) {
        $enabledOperators[(string)$row['extension']] = true;
    }

    if (!$enabledOperators) {
        fwrite(STDERR, "LIVE TEST BLOCKED: no enabled operators\n");
        exit(1);
    }

    $ami = new DialupAmiClient();
    $selectedOperator = null;

    foreach ($ami->queueStatus($queue) as $member) {
        $location = (string)($member['Location'] ?? '');

        if (!preg_match(
            '~^Local/([0-9]+)@from-queue/n$~D',
            $location,
            $matches
        )) {
            continue;
        }

        $extension = $matches[1];

        if (!isset($enabledOperators[$extension])) {
            continue;
        }

        if (
            (int)($member['Status'] ?? -1) !== 1 ||
            (int)($member['InCall'] ?? 1) !== 0 ||
            (int)($member['Paused'] ?? 1) !== 0
        ) {
            continue;
        }

        $state = $ami->extensionState($extension);

        if ((string)($state['Status'] ?? '') !== '0') {
            continue;
        }

        $selectedOperator = $extension;
        break;
    }

    $ami->close();

    if ($selectedOperator === null) {
        fwrite(STDERR, "LIVE TEST BLOCKED: no available operator\n");
        exit(1);
    }

    echo "AVAILABLE OPERATOR: {$selectedOperator}\n";

    if (!$executeLive) {
        echo "CALL EXECUTION STILL DISABLED\n";
        exit(0);
    }

    // Restrict the first live execution to the designated test.
    if (
        (int)$testJob['id'] !== 1000001258 ||
        (int)$testJob['group_id'] !== 115 ||
        $selectedOperator !== '450'
    ) {
        fwrite(STDERR, "LIVE EXECUTION BLOCKED: test scope mismatch\n");
        exit(1);
    }

    $db->exec("SET SESSION innodb_lock_wait_timeout = 3");

    $callAmi = new DialupAmiClient();

    try {
        $result = dialupLiveTest(
            $db,
            $callAmi,
            $testJob,
            $selectedOperator
        );

        echo json_encode(
            $result,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ) . PHP_EOL;

        exit(!empty($result['success']) ? 0 : 1);
    } finally {
        $callAmi->close();
    }
}
// Limit InnoDB lock waiting to 3 seconds for this connection only.
$db->exec("SET SESSION innodb_lock_wait_timeout = 3");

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
        j.phone,
        j.list_date,
        j.status,
        j.attempts_today,
        j.next_attempt_at,
        mq.is_managed,
        gs.enabled AS queue_enabled,
        gs.max_attempts_per_day,
        gs.retry_at_end,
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
    -- DIALUP_QUEUE_PRIORITY_V01
    LEFT JOIN dialup_queue_dispatch_settings qds
        ON qds.queue_id = j.group_id
    WHERE j.status = 'pending'
      AND MOD(j.id, {$workerCount}) = {$workerIndex}
      {$priorityQueueSql}
      AND j.list_date = CURDATE()
      AND (
          gs.max_attempts_per_day IS NULL
          OR j.attempts_today < gs.max_attempts_per_day
      )
      AND (
          j.next_attempt_at IS NULL
          OR j.next_attempt_at <= NOW()
      )
    ORDER BY
        COALESCE(qds.priority, 50) DESC,
        j.group_id,
        CASE
            WHEN gs.retry_at_end = 1
                 AND j.attempts_today > 0
            THEN 1
            ELSE 0
        END,
        j.id
    LIMIT 100
";

$jobs = $db->query($sql)->fetchAll();

// DIALUP_WORKER_FINAL_V01
// Only used by the STAGED priority worker execution path.
require_once '/opt/dialup/priority_worker_result_v01_staged.php';

function dialupEmitWorkerFinal(
    array $callResult = null,
    ?int $queueId = null
): void {
    global $workerIndex, $workerCount;

    if ($callResult === null) {
        $classification = [
            'status' => 'SAFE_FAILURE',
            'retry_worker' => true,
            'reason' => 'scan_exhausted_without_dispatch'
        ];
    } else {
        $classification = dialupClassifyWorkerResult($callResult);
    }

    $callId = $callResult['call_id'] ?? null;
    $cycle = getenv('DIALUP_PRIORITY_CYCLE');

    $record = [
        'protocol' => 2,
        'cycle_id' => $cycle === false ? null : $cycle,
        'worker_id' => (int)$workerIndex,
        'worker_count' => (int)$workerCount,
        'queue_id' => $queueId,
        'call_id' => $callId === null ? null : (int)$callId,
        'status' => $classification['status'],
        'retry_worker' => $classification['retry_worker'],
        'reason' => $classification['reason']
    ];

    echo 'DIALUP_WORKER_FINAL_V02 ' .
        json_encode(
            $record,
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . PHP_EOL;
}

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

        if ($executeOne) {
            $available = $result['available'];

            // Rotate operator preference between Workers.
            if ($workerMode && count($available) > 1) {
                $offset = $workerIndex % count($available);
                $available = array_merge(
                    array_slice($available, $offset),
                    array_slice($available, 0, $offset)
                );
            }

            foreach ($available as $extension) {
                $extension = (string)$extension;

                echo "  DISPATCH: Job {$job['id']}, " .
                    "Queue {$queue}, Operator {$extension}\n";

                // FRESH_AMI_ADMISSION_V11_STAGED
                // Recheck the exact operator immediately before
                // transactional reservation and Originate.
                // This does not replace dialupReserve().
                $freshMembers = $ami->queueStatus($queue);
                $freshReady = false;

                foreach ($freshMembers as $freshMember) {
                    $freshLocation = (string)(
                        $freshMember['Location'] ?? ''
                    );

                    if ($freshLocation !==
                        'Local/'.$extension.'@from-queue/n') {
                        continue;
                    }

                    if (!isset(
                        $freshMember['Status'],
                        $freshMember['InCall'],
                        $freshMember['Paused']
                    )) {
                        continue;
                    }

                    if ((int)$freshMember['Status'] !== 1 ||
                        (int)$freshMember['InCall'] !== 0 ||
                        (int)$freshMember['Paused'] !== 0) {
                        continue;
                    }

                    $freshState = $ami->extensionState($extension);

                    if (isset($freshState['Status']) &&
                        (string)$freshState['Status'] === '0') {
                        $freshReady = true;
                    }

                    break;
                }

                if (!$freshReady) {
                    echo "  BLOCKED: Operator no longer AMI-ready\n";
                    continue;
                }

                // Reservation remains authoritative for
                // concurrent operator/Job/call admission.
$callResult = dialupLiveTest(
                    $db,
                    $ami,
                    $job,
                    $extension
                );

                echo json_encode(
                    $callResult,
                    JSON_UNESCAPED_SLASHES
                ) . PHP_EOL;

                if (!empty($callResult['success'])) {
                    if ($workerMode) {
                        dialupEmitWorkerFinal($callResult, (int)$job["group_id"]);
                    }
                    if ($ami !== null) {
                        $ami->close();
                    }
                    exit(0);
                }

                $reason = (string)($callResult['reason'] ?? '');

                // These failures happen before Originate.
                // No additional attempt is recorded.
                if ($reason === 'operator_reserved') {
                    continue;
                }

                if ($reason === 'job_not_pending' ||
                    $reason === 'retry_not_eligible' ||
                    $reason === 'retry_not_due' ||
                    $reason === 'queue_concurrency_limit') {
                    break;
                }

                if ($reason === 'global_concurrency_limit') {
                    if ($workerMode) {
                        dialupEmitWorkerFinal($callResult, (int)$job["group_id"]);
                    }
                    if ($ami !== null) {
                        $ami->close();
                    }
                    exit(0);
                }

                // Unknown Originate state and other failures must
                // never trigger an automatic alternate call.
                if ($workerMode) {
                    dialupEmitWorkerFinal($callResult, (int)$job["group_id"]);
                }
                if ($ami !== null) {
                    $ami->close();
                }
                exit(1);
            }

            // Try the next eligible Job in this Worker's partition.
            continue;
        }

        echo "  DRY RUN: no call initiated\n";
    }
}

if ($ami !== null) {
    $ami->close();
}

// DIALUP_ENGINE_EXECUTION_LOGGING_V02
echo "\nJobs checked: " . count($jobs) . "\n";

if ($dryRun) {
    echo "DRY RUN COMPLETE - NO CHANGES MADE\n";
} elseif ($executeOne) {
    if ($workerMode) {
        dialupEmitWorkerFinal();
    }
    echo "EXECUTION SCAN COMPLETE - NO SUCCESSFUL DISPATCH IN THIS WORKER\n";
} else {
    echo "ENGINE SCAN COMPLETE\n";
}
