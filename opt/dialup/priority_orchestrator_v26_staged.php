<?php
// PRIORITY ORCHESTRATOR V02
// STAGED / PHP 7.4 / LIVE PLAN
// Never authorizes Originate or second-wave execution.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array(
        $argv[1],
        ['--preview', '--cutover-check'],
        true
    )) {
    fwrite(STDERR, "BLOCKED: Invalid mode\n");
    exit(3);
}

echo "=== STEP 268.50.751 ===\n";
echo "PARALLEL LIVE ORCHESTRATOR V26 - STAGED\n";

$dialupDir = '/opt/dialup/';

// CYCLE_LOCK_V08_STAGED
// Protects the entire STAGED orchestration cycle.
// Does not replace Production Scheduler or Worker Pool locks.
$cycleLockPath = '/run/dialup-priority-orchestrator-staged.lock';

if (is_link($cycleLockPath)) {
    echo "CYCLE_LOCK: BLOCKED_SYMLINK\n";
    exit(3);
}

$cycleLockHandle = fopen($cycleLockPath, 'c');

if ($cycleLockHandle === false) {
    echo "CYCLE_LOCK: OPEN_FAILED\n";
    exit(3);
}

if (!flock($cycleLockHandle, LOCK_EX | LOCK_NB)) {
    echo "CYCLE_LOCK: BUSY\n";
    fclose($cycleLockHandle);
    exit(3);
}

echo "CYCLE_LOCK: ACQUIRED\n";

// PRODUCTION_EXCLUSION_GUARD_V09
// Read-only lock inspection. Never stops or modifies services.
// Lock handles remain open for the duration of this check.
if (in_array('--cutover-check', $argv, true)) {
    $productionLocks = [
        'SCHEDULER' => '/var/run/dialup-scheduler.lock',
        'WORKER_POOL' => '/run/dialup-worker-pool.lock'
    ];

    $heldProductionLocks = [];

    foreach ($productionLocks as $name => $path) {
        if (!is_file($path) || is_link($path)) {
            echo "CUTOVER_$name: LOCK_FILE_INVALID\n";
            echo "CUTOVER_AUTHORIZED: NO\n";
            exit(3);
        }

        $handle = @fopen($path, 'r');

        if ($handle === false) {
            echo "CUTOVER_$name: LOCK_OPEN_FAILED\n";
            echo "CUTOVER_AUTHORIZED: NO\n";
            exit(3);
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            echo "CUTOVER_$name: BUSY\n";
            echo "CUTOVER_AUTHORIZED: NO\n";
            fclose($handle);
            exit(3);
        }

        $heldProductionLocks[] = $handle;
        echo "CUTOVER_$name: LOCK_ACQUIRED\n";
    }

    echo "CUTOVER_LOCKS: AVAILABLE_AT_CHECK_TIME\n";
    echo "CUTOVER_AUTHORIZED: NO\n";
    echo "CUTOVER_EXECUTION: DISABLED\n";
    echo "PRODUCTION_SERVICES: UNCHANGED\n";

    // This is a readiness check, not an execution handoff.
    // Locks are released when the process terminates.
    exit(0);
}

// Lock remains held until this PHP process exits.
// Kernel releases it on process termination.

$dependencies = [
    'priority_planner_v09_staged.php' =>
        '1782678f50eabfd7fef2521a4dbce31b4578e424a7ba5c21a17a30a12d516357',
    'engine_priority_v11_staged.php' =>
        'fadab06f4868624ddd295796096368bd1e0ac1685d33bf633fa11d800d290d99',
    'priority_worker_collector_v02_staged.php' =>
        'd7dd4e7d98a967c467b782f6765684f972fb723ab5bc42fd2d53b5ba5d96e341',
    'priority_postwave_gate_v01_staged.php' =>
        'a2151819c7eeaf42e920e5e8c448f391c0ee5b435c78ecc0e2e25eba0c637f5d',
    'priority_plan_transport_v01_staged.php' =>
        'aa1e44788162423c9a3a31df4db16cb11387f3143bbfac087f9ae833e561b8c8'
];

foreach ($dependencies as $name => $hash) {
    $path = $dialupDir.$name;

    if (!is_file($path) ||
        hash_file('sha256', $path) !== $hash) {
        echo "BLOCKED: Dependency mismatch: $name\n";
        exit(3);
    }
}

$enginePath = $dialupDir.'engine_priority_v11_staged.php';
$engineSource = file_get_contents($enginePath);

$guard = strpos(
    $engineSource,
    'STAGED SAFETY: Originate disabled'
);

$originate = strpos($engineSource, 'dialupLiveTest(');

if ($guard === false ||
    $originate === false ||
    $guard >= $originate) {
    exit("BLOCKED: Engine safety structure invalid\n");
}

echo "PASS: DEPENDENCY CHECKSUMS\n";
echo "PASS: ENGINE SAFETY GUARD\n";

require_once $dialupDir.'priority_plan_transport_v01_staged.php';
require_once $dialupDir.'priority_worker_collector_v02_staged.php';
require_once '/etc/freepbx.conf';

$temporaryFiles = [];
$previousCycle = getenv('DIALUP_PRIORITY_CYCLE');
$previousFile = getenv('DIALUP_PRIORITY_FILE');

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $settings = $db->query("
        SELECT parallel_enabled,max_workers,max_active_calls
        FROM dialup_dispatch_settings
        WHERE id=1
    ")->fetch();

    if (!$settings ||
        (int)$settings['parallel_enabled'] !== 1) {
        throw new RuntimeException('Parallel mode unavailable');
    }

    $workers = (int)$settings['max_workers'];
    $limit = (int)$settings['max_active_calls'];

    if ($workers < 1 || $workers > 8 ||
        $limit < 1 || $limit > 100) {
        throw new RuntimeException('Invalid dispatch limits');
    }

    // Planner reads live database and AMI availability.
    // It does not initiate calls.
    $plannerOutput = [];
    $plannerExit = -1;

    exec(
        '/usr/bin/php '.
        escapeshellarg(
            $dialupDir.'priority_planner_v09_staged.php'
        ).' 2>&1',
        $plannerOutput,
        $plannerExit
    );

    if ($plannerExit !== 0) {
        throw new RuntimeException('Priority Planner failed');
    }

    $plan = json_decode(
        implode("\n", $plannerOutput),
        true
    );

    if (!is_array($plan)) {
        throw new RuntimeException('Planner returned invalid JSON');
    }

    $cycle = $plan['cycle_id'] ?? '';

    if (!is_string($cycle)) {
        throw new RuntimeException('Invalid cycle identifier');
    }

    $check = dialupValidatePriorityPlan(
        $plan,
        $cycle,
        $workers,
        $limit,
        time()
    );

    if (!$check['valid']) {
        throw new RuntimeException(
            'Plan invalid: '.$check['reason']
        );
    }

    echo "PASS: LIVE PLANNER\n";
    echo "PASS: PLAN VALIDATION\n";
    echo "CYCLE: $cycle\n";
    echo "WORKERS: $workers\n";
    echo "GLOBAL_LIMIT: $limit\n";

    $assignments = $plan['assignments'];

    // PERSISTENT_CYCLE_JOURNAL_V23
    // Unresolved cycles block new assigned work.
    $priorityJournalFile =
        '/opt/dialup/priority_cycle_v23_state_staged.json';

    if (
        $assignments &&
        (file_exists($priorityJournalFile) ||
         is_link($priorityJournalFile))
    ) {
        throw new RuntimeException(
            'CYCLE_JOURNAL: UNRESOLVED_PREVIOUS_CYCLE'
        );
    }

    $priorityJournalState = null;

    $priorityJournalWrite = function (
        string $phase,
        string $key = '',
        array $details = []
    ) use (&$priorityJournalState, $priorityJournalFile): void {

        if (
            !is_array($priorityJournalState) ||
            is_link($priorityJournalFile)
        ) {
            throw new RuntimeException(
                'CYCLE_JOURNAL: INVALID_STATE'
            );
        }

        $priorityJournalState['phase'] = $phase;
        $priorityJournalState['updated_at_utc'] = gmdate('c');

        if ($key !== '') {
            $prior = $priorityJournalState['workers'][$key] ?? [];

            $priorityJournalState['workers'][$key] = array_merge(
                $prior,
                $details,
                ['observed_at_utc' => gmdate('c')]
            );
        }

        $json = json_encode(
            $priorityJournalState,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );

        if ($json === false) {
            throw new RuntimeException(
                'CYCLE_JOURNAL: JSON_FAILED'
            );
        }

        $tmpState = tempnam(
            '/opt/dialup/',
            '.priority-v23-write-'
        );

        if ($tmpState === false) {
            throw new RuntimeException(
                'CYCLE_JOURNAL: TEMP_FAILED'
            );
        }

        try {
            if (
                file_put_contents(
                    $tmpState,
                    $json."\n"
                ) !== strlen($json) + 1 ||
                !chmod($tmpState, 0600) ||
                !rename($tmpState, $priorityJournalFile)
            ) {
                throw new RuntimeException(
                    'CYCLE_JOURNAL: PERSIST_FAILED'
                );
            }
        } finally {
            if (is_file($tmpState)) {
                unlink($tmpState);
            }
        }
    };

    // PRODUCTION_CUTOVER_INTERLOCK_V19
    // Empty cycles remain read-only.
    // Any assigned cycle must exclude Production Scheduler
    // and Worker Pool before starting the first Worker.
    // Both locks remain held through the second wave.
    $cutoverLockHandles = [];

    if ($assignments) {
        echo "CUTOVER_INTERLOCK: REQUIRED\n";

        $cutoverLocks = [
            'SCHEDULER' => '/var/run/dialup-scheduler.lock',
            'WORKER_POOL' => '/run/dialup-worker-pool.lock'
        ];

        foreach ($cutoverLocks as $name => $path) {
            if (!is_file($path) || is_link($path)) {
                throw new RuntimeException(
                    'CUTOVER_BLOCKED: '.$name.'_LOCK_INVALID'
                );
            }

            // "c" opens without truncating the shared lock file.
            $handle = @fopen($path, 'c');

            if ($handle === false) {
                throw new RuntimeException(
                    'CUTOVER_BLOCKED: '.$name.'_LOCK_OPEN_FAILED'
                );
            }

            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                throw new RuntimeException(
                    'CUTOVER_BLOCKED: '.$name.'_LOCK_BUSY'
                );
            }

            $cutoverLockHandles[$name] = $handle;

            echo "CUTOVER_$name: LOCK_HELD\n";
        }

        // Defense in depth: a free lock alone must not
        // authorize execution while the service is active.
        $schedulerStatus = -1;
        $schedulerOutput = [];

        exec(
            '/usr/bin/systemctl is-active --quiet '.
            'dialup-scheduler.service 2>&1',
            $schedulerOutput,
            $schedulerStatus
        );

        if ($schedulerStatus === 0) {
            throw new RuntimeException(
                'CUTOVER_BLOCKED: PRODUCTION_SCHEDULER_ACTIVE'
            );
        }

        if ($schedulerStatus !== 3) {
            throw new RuntimeException(
                'CUTOVER_BLOCKED: SCHEDULER_STATE_UNVERIFIED'
            );
        }

        echo "CUTOVER_INTERLOCK: EXCLUSIVE\n";
        echo "CUTOVER_LOCKS: HELD_UNTIL_CYCLE_EXIT\n";
        // LOCK_FIRST_ADMISSION_V22
        // WATCHDOG_ADMISSION_GATE_V20
        // Read-only health check before any Worker launch.
        // Fail closed on stale Calls, long-running Workers,
        // recovery failures or watchdog execution errors.
        $watchdogPath =
            '/opt/dialup/priority_watchdog_v05_staged.sh';

        $watchdogHash =
            '68ab0ae139cb338d299874194f93004e6e8885129ecdb6bb6d358a0cb10de404';

        if (!is_file($watchdogPath) ||
            is_link($watchdogPath) ||
            hash_file('sha256', $watchdogPath) !== $watchdogHash) {
            throw new RuntimeException(
                'WATCHDOG_BLOCKED: DEPENDENCY_MISMATCH'
            );
        }

        $watchdogOutput = [];
        $watchdogExit = -1;

        exec(
            '/usr/bin/timeout -k 2s 12s /bin/bash ' .
            escapeshellarg($watchdogPath) .
            ' 2>&1',
            $watchdogOutput,
            $watchdogExit
        );

        echo "WATCHDOG_EXIT_CODE: $watchdogExit\n";

        foreach ($watchdogOutput as $line) {
            if (strpos($line, 'WATCHDOG_RESULT:') === 0 ||
                strpos($line, 'ALERT:') === 0 ||
                strpos($line, 'STALE_CALLS_TOTAL=') === 0) {
                echo $line."\n";
            }
        }

        if ($watchdogExit !== 0 ||
            count(array_filter(
                $watchdogOutput,
                function ($line) {
                    return $line === 'WATCHDOG_RESULT: HEALTHY';
                }
            )) !== 1 ||
            !in_array(
                'STALE_CALLS_TOTAL=0',
                $watchdogOutput,
                true
            )) {
            throw new RuntimeException(
                'WATCHDOG_BLOCKED: HEALTH_CHECK_FAILED'
            );
        }

        echo "PASS: WATCHDOG ADMISSION\n";


    } else {
        echo "CUTOVER_INTERLOCK: EMPTY_READ_ONLY_CYCLE\n";
    }

    echo "ASSIGNMENTS: ".
        json_encode($assignments)."\n";

    // Obtain baseline for DB reconciliation.
    $db->beginTransaction();

    try {
        $baseline = (int)$db->query("
            SELECT COALESCE(MAX(id),0)
            FROM dialup_calls
        ")->fetchColumn();

        $active = (int)$db->query("
            SELECT COUNT(*)
            FROM dialup_calls
            WHERE status NOT IN ('ended','failed')
        ")->fetchColumn();

        $db->rollBack();

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    if ($active > $limit) {
        throw new RuntimeException(
            'Global active call limit exceeded'
        );
    }

    echo "BASELINE_CALL_ID: $baseline\n";
    echo "GLOBAL_ACTIVE: $active\n";

    $createFile = function (string $prefix, array $data)
        use (&$temporaryFiles): string {

        $path = tempnam('/run', $prefix);

        if ($path === false) {
            throw new RuntimeException(
                'Temporary file creation failed'
            );
        }

        $temporaryFiles[] = $path;
        chmod($path, 0600);

        $json = json_encode(
            $data,
            JSON_THROW_ON_ERROR
        );

        if (file_put_contents(
            $path,
            $json,
            LOCK_EX
        ) !== strlen($json)) {
            throw new RuntimeException(
                'Temporary file write failed'
            );
        }

        return $path;
    };

    $planPath = $createFile(
        'dialup-live-plan-',
        $plan
    );

    // PARALLEL_FIRST_WAVE_V03_STAGED
    // Real Engine V10 processes, Originate guard retained.
    $results = [];
    $processes = [];
    $workerFiles = [];

    if (!$assignments) {
        echo "FIRST_WAVE: SKIPPED_NO_ASSIGNMENTS\n";
    } else {
        echo "FIRST_WAVE: PARALLEL_SAFETY_VALIDATION\n";

        // JOURNAL_FIRST_WAVE_START_V23
        if (
            file_exists($priorityJournalFile) ||
            is_link($priorityJournalFile)
        ) {
            throw new RuntimeException(
                'CYCLE_JOURNAL: UNRESOLVED_PREVIOUS_CYCLE'
            );
        }

        $priorityJournalState = [
            'version' => 23,
            'cycle_id' => $cycle,
            'owner_pid' => getmypid(),
            'created_at_utc' => gmdate('c'),
            'updated_at_utc' => gmdate('c'),
            'phase' => 'FIRST_WAVE_PREPARED',
            'manual_review_required' => true,
                'baseline_call_id' => (int)$baseline,
                'baseline_active_call_count' => (int)$active,
                'first_wave_assignments' => $assignments,
                'first_wave_call_ids' => [],
                'second_wave_cycle_id' => null,
                'second_wave_baseline_call_id' => null,
                'second_wave_assignments' => [],
                'second_wave_call_ids' => [],
                'second_wave_exit_codes' => [],
                'reconciliation_required' => true,
            'workers' => []
        ];

        $priorityJournalWrite('FIRST_WAVE_PREPARED');
        echo "CYCLE_JOURNAL: CREATED\n";

        putenv('DIALUP_PRIORITY_CYCLE='.$cycle);
        putenv('DIALUP_PRIORITY_FILE='.$planPath);

        $workerOverdue = false;

        try {
            // Advisory deadline only. Never kill a Worker.
            $deadline = microtime(true) + 10.0;

            foreach ($assignments as $worker => $queue) {
                $worker = (int)$worker;
                $queue = (int)$queue;

                $out = tempnam('/run', 'dialup-v03-out-');
                $err = tempnam('/run', 'dialup-v03-err-');

                if ($out === false || $err === false) {
                    throw new RuntimeException(
                        'Worker output file creation failed'
                    );
                }

                $workerFiles[] = $out;
                $workerFiles[] = $err;

                chmod($out, 0600);
                chmod($err, 0600);

                $priorityJournalWrite(
                    'FIRST_WAVE_LAUNCHING',
                    'first:'.$worker,
                    [
                        'worker' => $worker,
                        'queue' => $queue,
                        'state' => 'launching'
                    ]
                );
                $proc = proc_open(
                    [
                        '/usr/bin/php',
                        $enginePath,
                        '--execute-worker',
                        $worker.'/'.$workers
                    ],
                    [
                        0 => ['file', '/dev/null', 'r'],
                        1 => ['file', $out, 'w'],
                        2 => ['file', $err, 'w']
                    ],
                    $unused
                );

                if (!is_resource($proc)) {
                    throw new RuntimeException(
                        'Worker process start failed'
                    );
                }

                $processes[$worker] = [
                    'proc' => $proc,
                    'queue' => $queue,
                    'out' => $out,
                    'err' => $err,
                    'exit' => null
                ];

                                $child = proc_get_status($proc);

                if (
                    !isset($child['pid']) ||
                    (int)$child['pid'] <= 0
                ) {
                    throw new RuntimeException(
                        'CYCLE_JOURNAL: INVALID_CHILD_PID'
                    );
                }

                $priorityJournalWrite(
                    'FIRST_WAVE_RUNNING',
                    'first:'.$worker,
                    [
                        'pid' => (int)$child['pid'],
                        'state' => 'started'
                    ]
                );
echo "STARTED_WORKER=$worker QUEUE=$queue\n";
            }

            echo "PARALLEL_PROCESSES_STARTED: ".
                count($processes)."\n";

            do {
                $running = 0;

                foreach ($processes as &$p) {
                    if ($p['exit'] !== null) {
                        continue;
                    }

                    $status = proc_get_status($p['proc']);

                    if ($status['running']) {
                        $running++;
                    } else {
                        $p['exit'] = (int)$status['exitcode'];
                    }
                }
                unset($p);

                if ($running === 0) {
                    break;
                }

                if (!$workerOverdue &&
                    microtime(true) >= $deadline) {
                    $workerOverdue = true;
                    $priorityJournalWrite('FIRST_WAVE_OVERDUE');

                    echo "WORKER_DEADLINE_EXCEEDED: ".
                        "WAITING_FOR_SAFE_COMPLETION\n";
                }

                usleep(20000);
            } while (true);

            foreach ($processes as $worker => &$p) {
                proc_close($p['proc']);
                $p['proc'] = null;

                $stdout = file_get_contents($p['out']);
                $stderr = file_get_contents($p['err']);

                if ($stdout === false || $stderr === false ||
                    strlen($stdout) + strlen($stderr) > 1048576) {
                    throw new RuntimeException(
                        'Invalid Worker output'
                    );
                }

                $exitCode = $p['exit'];

                $results[(string)$worker] = [
                    'output' => $stdout,
                    'exit_code' => $exitCode
                ];

                                $priorityJournalWrite(
                    'FIRST_WAVE_COLLECTING',
                    'first:'.$worker,
                    [
                        'state' => 'exited',
                        'exit_code' => $exitCode
                    ]
                );
echo "WORKER=$worker EXIT=$exitCode\n";

                // WORKER_RESULT_GATE_V15
                // Exit 0 is not success by itself.
                // The Post-Wave Gate must validate the final
                // Worker record and reconcile MariaDB.
                if ($exitCode !== 0 && $exitCode !== 3) {
                    throw new RuntimeException(
                        'BLOCKED: Unexpected Worker exit code'
                    );
                }

                if ($exitCode === 3) {
                    if (strpos(
                        $stderr,
                        'STAGED SAFETY: Originate disabled'
                    ) === false) {
                        throw new RuntimeException(
                            'BLOCKED: Unrecognized Worker rejection'
                        );
                    }
                } elseif (trim($stderr) !== '') {
                    throw new RuntimeException(
                        'BLOCKED: Worker reported STDERR'
                    );
                }
            }
            unset($p);

            if ($workerOverdue) {
                throw new RuntimeException(
                    'BLOCKED: Worker deadline exceeded; '.
                    'all Workers completed without forced termination'
                );
            }

            echo "PASS: WORKER RESULTS COLLECTED FOR GATE\n";

        } finally {
            foreach ($processes as $p) {
                if (is_resource($p['proc'])) {
                    // Never terminate a Worker that may have
                    // reached AMI Originate.
                    do {
                        $finalStatus = proc_get_status($p['proc']);

                        if (!$finalStatus['running']) {
                            break;
                        }

                        usleep(100000);
                    } while (true);

                    proc_close($p['proc']);
                }
            }

            foreach ($workerFiles as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }
    $manifest = [
        'cycle_id' => $cycle,
        'workers' => $workers,
        'baseline_id' => $baseline,
        'assignments' => $assignments,
        'worker_results' => $results
    ];

    $manifestPath = $createFile(
        'dialup-live-gate-',
        $manifest
    );

    $gateOutput = [];
    $gateExit = -1;

    exec(
        '/usr/bin/php '.
        escapeshellarg(
            $dialupDir.'priority_postwave_gate_v01_staged.php'
        ).' '.
        escapeshellarg($manifestPath).
        ' 2>&1',
        $gateOutput,
        $gateExit
    );

    foreach ($gateOutput as $line) {
        if (strpos($line, 'GATE:') === 0 ||
            strpos($line, 'REASON:') === 0 ||
            strpos($line, 'WORKERS_VERIFIED:') === 0 ||
            strpos($line, 'CALLS_VERIFIED:') === 0) {
            echo $line."\n";
        }
    }

    echo "GATE_EXIT_CODE: $gateExit\n";

    if (!$assignments) {
        if ($gateExit !== 0 ||
            !in_array('GATE: VERIFIED', $gateOutput, true)) {
            throw new RuntimeException(
                'Empty-cycle reconciliation failed'
            );
        }

        echo "PASS: EMPTY CYCLE VERIFIED\n";
    } else {
        if ($gateExit === 2 &&
            in_array('GATE: BLOCKED', $gateOutput, true)) {
            echo "PASS: ASSIGNED CYCLE SAFELY BLOCKED\n";
            echo "SECOND_WAVE_AUTHORIZED: NO\n";
            throw new RuntimeException(
                'BLOCKED: First wave did not receive verified execution results'
            );
        }

        if ($gateExit !== 0 ||
            !in_array('GATE: VERIFIED', $gateOutput, true) ||
            !in_array('SECOND_WAVE_AUTHORIZED: NO', $gateOutput, true)) {
            throw new RuntimeException(
                'BLOCKED: Unexpected Post-Wave Gate result'
            );
        }

        echo "PASS: FIRST WAVE DB RECONCILIATION\n";

        // No further execution when any Worker result is uncertain.
        require_once '/opt/dialup/priority_worker_parser_v02_staged.php';

        $completedWorkers = [];
        $retryableWorkers = [];

        foreach ($assignments as $worker => $queue) {
            $entry = $results[$worker] ?? null;

            if (!is_array($entry)) {
                throw new RuntimeException(
                    'BLOCKED: Missing Worker result'
                );
            }

            $parsed = dialupParseWorkerFinalV02(
                $entry['output'],
                $entry['exit_code'],
                $cycle,
                (int)$worker,
                $workers,
                (int)$queue
            );

            if (!in_array(
                $parsed['status'],
                ['SUCCESS', 'SAFE_FAILURE'],
                true
            )) {
                throw new RuntimeException(
                    'BLOCKED: Unsafe Worker result'
                );
            }

            // WORKER_RETRY_ADMISSION_V12
            // Reuse is permitted only after a verified SAFE_FAILURE.
            if ($parsed['status'] === 'SUCCESS') {
                if ($parsed['retry_worker'] !== false) {
                    throw new RuntimeException(
                        'BLOCKED: Successful Worker requested retry'
                    );
                }

                
                // RECOVERY_CALL_ID_CAPTURE_V25
                // Persist only a parser-verified successful call.
                $validatedCallId = (int)$parsed['call_id'];

                if (
                    $validatedCallId <= (int)$baseline ||
                    in_array(
                        $validatedCallId,
                        $priorityJournalState['first_wave_call_ids'],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'RECOVERY_JOURNAL: INVALID_FIRST_WAVE_CALL_ID'
                    );
                }

                $priorityJournalState['first_wave_call_ids'][] =
                    $validatedCallId;

                $priorityJournalWrite(
                    'FIRST_WAVE_COLLECTING',
                    'first:'.$worker,
                    [
                        'call_id' => $validatedCallId
                    ]
                );
                $completedWorkers[(int)$worker] = true;

            } elseif ($parsed['status'] === 'SAFE_FAILURE') {
                if ($parsed['retry_worker'] !== true ||
                    $parsed['call_id'] !== null) {
                    throw new RuntimeException(
                        'BLOCKED: Unsafe retry instruction'
                    );
                }

                $retryableWorkers[(int)$worker] = true;

            } else {
                throw new RuntimeException(
                    'BLOCKED: Unverified Worker retry status'
                );
            }
        }

        // Obtain a fresh AMI-aware plan.
        // Planner V08 only reads AMI and MariaDB.
        $freshOutput = [];
        $freshExit = -1;

        exec(
            '/usr/bin/php '.
            escapeshellarg(
                '/opt/dialup/priority_planner_v09_staged.php'
            ).' 2>&1',
            $freshOutput,
            $freshExit
        );

        if ($freshExit !== 0) {
            throw new RuntimeException(
                'BLOCKED: Fresh AMI planning failed'
            );
        }

        $freshPlan = json_decode(
            implode("\n", $freshOutput),
            true
        );

        if (!is_array($freshPlan)) {
            throw new RuntimeException(
                'BLOCKED: Invalid fresh plan JSON'
            );
        }

        $freshCycle = $freshPlan['cycle_id'] ?? '';

        if (!is_string($freshCycle)) {
            throw new RuntimeException(
                'BLOCKED: Invalid fresh cycle'
            );
        }

        $freshCheck = dialupValidatePriorityPlan(
            $freshPlan,
            $freshCycle,
            $workers,
            $limit,
            time()
        );

        if (!$freshCheck['valid']) {
            throw new RuntimeException(
                'BLOCKED: Fresh plan validation failed'
            );
        }

        // Recheck configuration and calls after AMI planning.
        // Changes are treated conservatively.
        $db->beginTransaction();

        try {
            $currentSettings = $db->query("
                SELECT parallel_enabled,max_workers,max_active_calls
                FROM dialup_dispatch_settings WHERE id=1
            ")->fetch();

            $currentMaxId = (int)$db->query("
                SELECT COALESCE(MAX(id),0)
                FROM dialup_calls
            ")->fetchColumn();

            $currentActive = (int)$db->query("
                SELECT COUNT(*)
                FROM dialup_calls
                WHERE status NOT IN ('ended','failed')
            ")->fetchColumn();

            $db->rollBack();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }

        if (!$currentSettings ||
            (int)$currentSettings['parallel_enabled'] !== 1 ||
            (int)$currentSettings['max_workers'] !== $workers ||
            (int)$currentSettings['max_active_calls'] !== $limit ||
            $currentMaxId < $baseline ||
            $currentActive > $limit) {
            throw new RuntimeException(
                'BLOCKED: Changed or inconsistent dispatch state'
            );
        }

        // PRIORITY_FALLBACK_V07_STAGED
        // Fresh Planner has already checked AMI.
        // Second wave remains execution-disabled.
        require_once '/opt/dialup/priority_fallback_v01_staged.php';

        // FULL_QUEUE_SNAPSHOT_V11
        // Planning only. Second-wave execution stays disabled.

        if (!isset($freshPlan['queue_snapshot']) ||
            !is_array($freshPlan['queue_snapshot']) ||
            !isset($freshPlan['assignments']) ||
            !is_array($freshPlan['assignments'])) {
            throw new RuntimeException(
                'BLOCKED: Missing queue snapshot'
            );
        }

        $fallbackQueues = [];
        $knownQueues = [];

        foreach ($freshPlan['queue_snapshot'] as $q) {
            if (!is_array($q)) {
                throw new RuntimeException(
                    'BLOCKED: Invalid queue entry'
                );
            }

            $required = [
                'queue_id', 'priority', 'enabled',
                'managed', 'schedule', 'jobs',
                'operators', 'limit', 'active',
                'worker_jobs'
            ];

            foreach ($required as $field) {
                if (!array_key_exists($field, $q)) {
                    throw new RuntimeException(
                        'BLOCKED: Missing field ' . $field
                    );
                }
            }

            $id = (int)$q['queue_id'];

            if ($id <= 0 ||
                isset($knownQueues[$id]) ||
                !is_array($q['worker_jobs']) ||
                count($q['worker_jobs']) !== $workers) {
                throw new RuntimeException(
                    'BLOCKED: Invalid queue identity or distribution'
                );
            }

            $total = 0;

            for ($w = 0; $w < $workers; $w++) {
                if (!array_key_exists($w, $q['worker_jobs']) ||
                    !is_int($q['worker_jobs'][$w]) ||
                    $q['worker_jobs'][$w] < 0) {
                    throw new RuntimeException(
                        'BLOCKED: Invalid worker job count'
                    );
                }

                $total += $q['worker_jobs'][$w];
            }

            if (!is_int($q['jobs']) ||
                $q['jobs'] !== $total ||
                !is_int($q['operators']) ||
                $q['operators'] < 0 ||
                !is_int($q['limit']) ||
                $q['limit'] < 1 ||
                !is_int($q['active']) ||
                $q['active'] < 0 ||
                $q['active'] > $q['limit'] ||
                !is_bool($q['enabled']) ||
                !is_bool($q['managed']) ||
                !is_bool($q['schedule'])) {
                throw new RuntimeException(
                    'BLOCKED: Inconsistent queue snapshot'
                );
            }

            $knownQueues[$id] = true;
            $fallbackQueues[] = $q;
        }

        foreach ($freshPlan['assignments'] as $worker => $queue) {
            if (!ctype_digit((string)$worker) ||
                (int)$worker >= $workers ||
                !is_int($queue) ||
                !isset($knownQueues[$queue])) {
                throw new RuntimeException(
                    'BLOCKED: Invalid fresh assignment'
                );
            }
        }

        echo "PASS: FULL QUEUE SNAPSHOT VALIDATED\n";
        echo "FALLBACK_QUEUE_COUNT: " .
            count($fallbackQueues) . "\n";
        // Conservative call reconciliation check.
        $maxVerifiedCallId = $baseline;

        foreach ($results as $worker => $entry) {
            $queue = (int)$assignments[$worker];

            $parsed = dialupParseWorkerFinalV02(
                $entry['output'],
                $entry['exit_code'],
                $cycle,
                (int)$worker,
                $workers,
                $queue
            );

            if ($parsed['status'] === 'SUCCESS') {
                $maxVerifiedCallId = max(
                    $maxVerifiedCallId,
                    (int)$parsed['call_id']
                );
            }
        }

        if ($currentMaxId > $maxVerifiedCallId) {
            throw new RuntimeException(
                'BLOCKED: Unverified new calls detected'
            );
        }

        $fallbackPlan = dialupPriorityFallback(
            $fallbackQueues,
            $workers,
            $limit,
            $currentActive,
            array_keys($completedWorkers),
            []
        );

        $candidates = $fallbackPlan['worker_queue'];

        // Validate that Workers from the first wave are only
        // reused when their result explicitly permits retry.
        foreach ($candidates as $worker => $queue) {
            $worker = (int)$worker;
            $queue = (int)$queue;

            if ($worker < 0 || $worker >= $workers ||
                $queue <= 0) {
                throw new RuntimeException(
                    'BLOCKED: Invalid fallback assignment'
                );
            }

            if (array_key_exists($worker, $assignments) &&
                !isset($retryableWorkers[$worker])) {
                throw new RuntimeException(
                    'BLOCKED: Worker retry not authorized'
                );
            }

            if (isset($completedWorkers[$worker])) {
                throw new RuntimeException(
                    'BLOCKED: Completed Worker reassigned'
                );
            }
        }

        echo "PASS: WORKER RETRY ADMISSION VALIDATED\n";
        echo "RETRYABLE_WORKERS: " .
            json_encode(array_keys($retryableWorkers)) . "\n";

        echo "PASS: PRIORITY FALLBACK CALCULATED\n";
        echo "PASS: FRESH AMI AND DB REPLANNING\n";
        echo "FRESH_GLOBAL_ACTIVE: $currentActive\n";
        echo "FRESH_CALL_MAX_ID: $currentMaxId\n";
        echo "COMPLETED_WORKERS: ".
            json_encode(array_keys($completedWorkers))."\n";
        echo "SECOND_WAVE_CANDIDATES: ".
            json_encode($candidates)."\n";        echo "SECOND_WAVE_AUTHORIZED: NO\n";
        // SECOND_WAVE_ENGINE_PREVIEW_V16
        // Read-only Engine verification after successful Gate.
        // Never uses --execute-worker or AMI Originate.
        $secondWavePlan = [
            'version' => 1,
            'cycle_id' => bin2hex(random_bytes(16)),
            'created_at' => time(),
            'expires_at' => time() + 30,
            'workers' => $workers,
            'global_limit' => $limit,
            'assignments' => $candidates
        ];

        $secondWaveCheck = dialupValidatePriorityPlan(
            $secondWavePlan,
            $secondWavePlan['cycle_id'],
            $workers,
            $limit,
            time()
        );

        if (!$secondWaveCheck['valid']) {
            throw new RuntimeException(
                'BLOCKED: Second-wave transport validation failed'
            );
        }

        echo "PASS: SECOND-WAVE PLAN VALIDATED\n";

        $secondWavePreviewReady = [];

        if ($candidates) {
            $secondWavePath = $createFile(
                'dialup-second-wave-preview-',
                $secondWavePlan
            );

            foreach ($candidates as $secondWorker => $secondQueue) {
                $secondWorker = (int)$secondWorker;
                $secondQueue = (int)$secondQueue;

                if ($secondWorker < 0 ||
                    $secondWorker >= $workers ||
                    $secondQueue <= 0) {
                    throw new RuntimeException(
                        'BLOCKED: Invalid second-wave assignment'
                    );
                }

                $previewOutput = [];
                $previewExit = -1;

                exec(
                    '/usr/bin/php ' .
                    escapeshellarg(
                        '/opt/dialup/engine_priority_v11_staged.php'
                    ) .
                    ' --priority-preview ' .
                    escapeshellarg($secondWorker.'/'.$workers) .
                    ' ' .
                    escapeshellarg($secondWavePlan['cycle_id']) .
                    ' ' .
                    escapeshellarg($secondWavePath) .
                    ' 2>&1',
                    $previewOutput,
                    $previewExit
                );

                $previewText = implode("\n", $previewOutput);

                $expectedPrefix =
                    'WORKER '.$secondWorker.': QUEUE '.
                    $secondQueue.'; MATCHING_JOBS=';

                if ($previewExit !== 0 ||
                    count($previewOutput) !== 1 ||
                    strpos($previewText, $expectedPrefix) !== 0) {
                    throw new RuntimeException(
                        'BLOCKED: Second-wave Worker preview failed'
                    );
                }

                $jobCount = substr(
                    $previewText,
                    strlen($expectedPrefix)
                );

                if ($jobCount === '' ||
                    !ctype_digit($jobCount)) {
                    throw new RuntimeException(
                        'BLOCKED: Invalid Worker preview count'
                    );
                }

                echo "SECOND_WAVE_PREVIEW_WORKER=$secondWorker".
                    " QUEUE=$secondQueue".
                    " MATCHING_JOBS=$jobCount\n";

                if ((int)$jobCount > 0) {
                    $secondWavePreviewReady[$secondWorker] = $secondQueue;
                }
            }
        }

        // SECOND_WAVE_ADMISSION_V17
        // Engine preview is authoritative for matching Jobs.
        // No matching Jobs means no executable assignment.
        $admitted = [];

        foreach ($secondWavePreviewReady as $worker => $queue) {
            if (!array_key_exists($worker, $candidates) ||
                (int)$candidates[$worker] !== (int)$queue) {
                throw new RuntimeException(
                    'BLOCKED: Preview assignment mismatch'
                );
            }

            $admitted[(int)$worker] = (int)$queue;
        }

        // Check that dispatch configuration and call state
        // have not changed while previews were running.
        $finalSettings = $db->query("
            SELECT parallel_enabled, max_workers, max_active_calls
            FROM dialup_dispatch_settings WHERE id=1
        ")->fetch(PDO::FETCH_ASSOC);

        $finalMaxId = (int)$db->query("
            SELECT COALESCE(MAX(id),0) FROM dialup_calls
        ")->fetchColumn();

        $finalActive = (int)$db->query("
            SELECT COUNT(*) FROM dialup_calls
            WHERE status NOT IN ('ended','failed')
        ")->fetchColumn();

        if (!$finalSettings ||
            (int)$finalSettings['parallel_enabled'] !== 1 ||
            (int)$finalSettings['max_workers'] !== $workers ||
            (int)$finalSettings['max_active_calls'] !== $limit ||
            $finalMaxId !== $currentMaxId ||
            $finalActive !== $currentActive ||
            $finalActive > $limit) {
            throw new RuntimeException(
                'BLOCKED: State changed during second-wave preview'
            );
        }

        // Revalidate the reduced plan after removing Workers
        // without matching Jobs.
        $finalPlan = [
            'version' => 1,
            'cycle_id' => bin2hex(random_bytes(16)),
            'created_at' => time(),
            'expires_at' => time() + 30,
            'workers' => $workers,
            'global_limit' => $limit,
            'assignments' => $admitted
        ];

        $finalValidation = dialupValidatePriorityPlan(
            $finalPlan,
            $finalPlan['cycle_id'],
            $workers,
            $limit,
            time()
        );

        if (!$finalValidation['valid']) {
            throw new RuntimeException(
                'BLOCKED: Final second-wave plan invalid'
            );
        }

        echo "PASS: SECOND-WAVE ADMISSION VALIDATED\n";
        echo "SECOND_WAVE_PREVIEW_READY: ".
            json_encode($secondWavePreviewReady)."\n";
        echo "SECOND_WAVE_ADMITTED: ".
            json_encode($admitted)."\n";
        echo "SECOND_WAVE_ADMITTED_COUNT: ".
            count($admitted)."\n";

        if (!$admitted) {
            echo "SECOND_WAVE_DISPATCH: SKIPPED_NO_ELIGIBLE_JOBS\n";
        } else {
            // SECOND_WAVE_EXECUTOR_V18_STAGED
            // The pinned Engine V11 always blocks Originate.
            // This is a guarded worker lifecycle test only.
            if (hash_file(
                    'sha256',
                    '/opt/dialup/engine_priority_v11_staged.php'
                ) !==
                'fadab06f4868624ddd295796096368bd1e0ac1685d33bf633fa11d800d290d99') {
                throw new RuntimeException(
                    'BLOCKED: Second-wave Engine checksum changed'
                );
            }

            // SECOND_WAVE_RECOVERY_ADMISSION_V21
            // Fail closed if current call state is uncertain.
            // No recovery execution or database mutation.

            // SECOND_WAVE_WATCHDOG_REFRESH_V22
            // Read-only. Does not interrupt any Worker.
            echo "SECOND_WAVE_WATCHDOG_CHECK: START\n";

            $secondWatchdogPath =
                '/opt/dialup/priority_watchdog_v05_staged.sh';

            if (!is_file($secondWatchdogPath) ||
                is_link($secondWatchdogPath) ||
                hash_file('sha256', $secondWatchdogPath) !==
                '68ab0ae139cb338d299874194f93004e6e8885129ecdb6bb6d358a0cb10de404') {
                throw new RuntimeException(
                    'SECOND_WAVE_BLOCKED: WATCHDOG_DEPENDENCY_MISMATCH'
                );
            }

            $secondWatchdogOutput = [];
            $secondWatchdogExit = -1;

            exec(
                '/usr/bin/timeout -k 2s 12s /bin/bash '.
                escapeshellarg($secondWatchdogPath).
                ' 2>&1',
                $secondWatchdogOutput,
                $secondWatchdogExit
            );

            echo "SECOND_WAVE_WATCHDOG_EXIT_CODE: ".
                $secondWatchdogExit."\n";

            foreach ($secondWatchdogOutput as $line) {
                if (strpos($line, 'ALERT:') === 0 ||
                    strpos($line, 'WATCHDOG_RESULT:') === 0 ||
                    strpos($line, 'STALE_CALLS_TOTAL=') === 0) {
                    echo "SECOND_WAVE_".$line."\n";
                }
            }

            if ($secondWatchdogExit !== 0 ||
                !in_array(
                    'WATCHDOG_RESULT: HEALTHY',
                    $secondWatchdogOutput,
                    true
                ) ||
                !in_array(
                    'STALE_CALLS_TOTAL=0',
                    $secondWatchdogOutput,
                    true
                )) {
                throw new RuntimeException(
                    'SECOND_WAVE_BLOCKED: WATCHDOG_UNHEALTHY'
                );
            }

            echo "PASS: SECOND-WAVE WATCHDOG\n";
            echo "SECOND_WAVE_RECOVERY_CHECK: START\n";

            $recoveryScript =
                '/opt/dialup/post_originate_recovery_v04_guard_staged.php';

            if (!is_file($recoveryScript) ||
                is_link($recoveryScript) ||
                hash_file('sha256', $recoveryScript) !==
                '2f8d0e02b214a36b8e2d93d18ae00ead3f66c4490d9e47b20e4fd1ab7d7e1ba9') {
                throw new RuntimeException(
                    'RECOVERY_BLOCKED: DEPENDENCY_MISMATCH'
                );
            }

            $recoveryOutput = [];
            $recoveryExit = -1;

            exec(
                '/usr/bin/timeout -k 2s 12s /usr/bin/php '.
                escapeshellarg($recoveryScript).
                ' --dry-run 2>&1',
                $recoveryOutput,
                $recoveryExit
            );

            if ($recoveryExit !== 0 ||
                !in_array('Candidates: 0', $recoveryOutput, true) ||
                !in_array(
                    'NO POST-ORIGINATE RECOVERY CANDIDATES',
                    $recoveryOutput,
                    true
                )) {
                throw new RuntimeException(
                    'RECOVERY_BLOCKED: POST_ORIGINATE_REQUIRES_REVIEW'
                );
            }

            echo "PASS: POST-ORIGINATE RECOVERY CHECK\n";

            // Fresh database snapshot immediately before
            // launching the second-wave worker processes.
            $safety = $db->query("
                SELECT
                    COALESCE(MAX(id),0) AS max_id,
                    COUNT(*) AS active,
                    COALESCE(SUM(
                        CASE
                          WHEN status IN ('reserved','originating')
                          THEN 1 ELSE 0
                        END
                    ),0) AS uncertain,
                    COALESCE(SUM(
                        CASE
                          WHEN updated_at <=
                               DATE_SUB(NOW(), INTERVAL 180 SECOND)
                          THEN 1 ELSE 0
                        END
                    ),0) AS stale
                FROM dialup_calls
                WHERE status NOT IN ('ended','failed')
            ")->fetch(PDO::FETCH_ASSOC);

            $allMaxId = (int)$db->query("
                SELECT COALESCE(MAX(id),0)
                FROM dialup_calls
            ")->fetchColumn();

            if (!$safety ||
                $allMaxId !== $finalMaxId ||
                (int)$safety['active'] !== $finalActive ||
                (int)$safety['active'] > $limit ||
                (int)$safety['uncertain'] !== 0 ||
                (int)$safety['stale'] !== 0) {
                throw new RuntimeException(
                    'RECOVERY_BLOCKED: CALL_STATE_UNSAFE_OR_CHANGED'
                );
            }

            echo "PASS: SECOND-WAVE CALL STATE VERIFIED\n";
            echo "RECOVERY_UNCERTAIN_CALLS: 0\n";
            echo "RECOVERY_STALE_CALLS: 0\n";
            echo "PASS: SECOND-WAVE RECOVERY ADMISSION\n";

            // Existing V18 guarded execution follows.
            // Engine V11 still blocks AMI Originate.
                          // JOURNAL_SECOND_WAVE_START_V23
                            // RECOVERY_SECOND_WAVE_METADATA_V25
              $priorityJournalState['second_wave_cycle_id'] =
                  (string)$finalPlan['cycle_id'];

              $priorityJournalState['second_wave_baseline_call_id'] =
                  (int)$finalMaxId;

              $priorityJournalState['second_wave_assignments'] =
                  $admitted;

              $priorityJournalWrite('SECOND_WAVE_PREPARED');
echo "SECOND_WAVE_DISPATCH: GUARDED_WORKERS\n";

            $finalPath = $createFile(
                'dialup-second-wave-final-',
                $finalPlan
            );

            $secondProcesses = [];
            $secondResults = [];
            $secondFiles = [];
            $secondOverdue = false;

            putenv(
                'DIALUP_PRIORITY_CYCLE='.$finalPlan['cycle_id']
            );
            putenv('DIALUP_PRIORITY_FILE='.$finalPath);

            try {
                $secondDeadline = microtime(true) + 10.0;

                // Start all admitted workers before waiting.
                foreach ($admitted as $worker => $queue) {
                    $worker = (int)$worker;
                    $queue = (int)$queue;

                    $out = tempnam('/run', 'dialup-sw-out-');
                    $err = tempnam('/run', 'dialup-sw-err-');

                    if ($out === false || $err === false) {
                        throw new RuntimeException(
                            'BLOCKED: Second-wave output allocation'
                        );
                    }

                    $secondFiles[] = $out;
                    $secondFiles[] = $err;

                    chmod($out, 0600);
                    chmod($err, 0600);

                    $priorityJournalWrite(
                        'SECOND_WAVE_LAUNCHING',
                        'second:'.$worker,
                        [
                            'worker' => $worker,
                            'queue' => $queue,
                            'state' => 'launching'
                        ]
                    );
                    $proc = proc_open(
                        [
                            '/usr/bin/php',
                            '/opt/dialup/engine_priority_v11_staged.php',
                            '--execute-worker',
                            $worker.'/'.$workers
                        ],
                        [
                            0 => ['file', '/dev/null', 'r'],
                            1 => ['file', $out, 'w'],
                            2 => ['file', $err, 'w']
                        ],
                        $unused
                    );

                    if (!is_resource($proc)) {
                        throw new RuntimeException(
                            'BLOCKED: Second-wave worker launch'
                        );
                    }

                    $secondProcesses[$worker] = [
                        'proc' => $proc,
                        'queue' => $queue,
                        'out' => $out,
                        'err' => $err,
                        'exit' => null
                    ];

                                        $child = proc_get_status($proc);

                    if (
                        !isset($child['pid']) ||
                        (int)$child['pid'] <= 0
                    ) {
                        throw new RuntimeException(
                            'CYCLE_JOURNAL: INVALID_CHILD_PID'
                        );
                    }

                    $priorityJournalWrite(
                        'SECOND_WAVE_RUNNING',
                        'second:'.$worker,
                        [
                            'pid' => (int)$child['pid'],
                            'state' => 'started'
                        ]
                    );
echo "SECOND_WAVE_STARTED_WORKER=$worker".
                        " QUEUE=$queue\n";
                }

                echo "SECOND_WAVE_PROCESSES_STARTED: ".
                    count($secondProcesses)."\n";

                // No forced termination, including on timeout.
                do {
                    $running = 0;

                    foreach ($secondProcesses as &$p) {
                        if ($p['exit'] !== null) {
                            continue;
                        }

                        $status = proc_get_status($p['proc']);

                        if ($status['running']) {
                            $running++;
                        } else {
                            $p['exit'] = (int)$status['exitcode'];
                        }
                    }
                    unset($p);

                    if ($running === 0) {
                        break;
                    }

                    if (!$secondOverdue &&
                        microtime(true) >= $secondDeadline) {
                        $secondOverdue = true;
                        $priorityJournalWrite('SECOND_WAVE_OVERDUE');
                        echo "SECOND_WAVE_DEADLINE: ".
                            "WAITING_FOR_SAFE_COMPLETION\n";
                    }

                    usleep(20000);
                } while (true);

                foreach ($secondProcesses as $worker => &$p) {
                    proc_close($p['proc']);
                    $p['proc'] = null;

                    $stdout = file_get_contents($p['out']);
                    $stderr = file_get_contents($p['err']);

                    if ($stdout === false ||
                        $stderr === false ||
                        strlen($stdout) + strlen($stderr) > 1048576) {
                        throw new RuntimeException(
                            'BLOCKED: Invalid second-wave output'
                        );
                    }

                    $secondResults[(string)$worker] = [
                        'output' => $stdout,
                        'exit_code' => $p['exit']
                    ];

                                        $priorityJournalWrite(
                        'SECOND_WAVE_COLLECTING',
                        'second:'.$worker,
                        [
                            'state' => 'exited',
                            'exit_code' => $p['exit']
                        ]
                    );
echo "SECOND_WAVE_WORKER=$worker".
                        " EXIT=".$p['exit']."\n";
                }
                unset($p);

                if ($secondOverdue) {
                    throw new RuntimeException(
                        'BLOCKED: Second-wave deadline exceeded'
                    );
                }

            } finally {
                // Wait safely if launch or collection failed.
                foreach ($secondProcesses as $p) {
                    if (is_resource($p['proc'])) {
                        do {
                            $status = proc_get_status($p['proc']);

                            if (!$status['running']) {
                                break;
                            }

                            usleep(100000);
                        } while (true);

                        proc_close($p['proc']);
                    }
                }

                foreach ($secondFiles as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }

                    // RECOVERY_SECOND_WAVE_CALL_IDS_V26
        // Record every Worker exit; only parser-verified SUCCESS owns a Call ID.
        // Runs after all child processes finish and before the post-wave gate.
        foreach ($secondResults as $secondWorker => $entry) {
            $secondWorkerId = (int)$secondWorker;

            if (!array_key_exists($secondWorkerId, $admitted)) {
                throw new RuntimeException(
                    'RECOVERY_JOURNAL: UNKNOWN_SECOND_WORKER'
                );
            }

            $secondExit = (int)$entry['exit_code'];

            $priorityJournalState['second_wave_exit_codes'][
                (string)$secondWorkerId
            ] = $secondExit;

            $priorityJournalWrite(
                'SECOND_WAVE_COLLECTING',
                'second:'.$secondWorkerId,
                ['exit_code' => $secondExit]
            );

            if ($secondExit !== 0) {
                continue;
            }

            $secondParsed = dialupParseWorkerFinalV02(
                $entry['output'],
                $secondExit,
                (string)$finalPlan['cycle_id'],
                $secondWorkerId,
                $workers,
                (int)$admitted[$secondWorkerId]
            );

            if (
                !is_array($secondParsed) ||
                !in_array(
                    $secondParsed['status'] ?? null,
                    ['SUCCESS', 'SAFE_FAILURE'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'RECOVERY_JOURNAL: INVALID_SECOND_RESULT'
                );
            }

            if ($secondParsed['status'] === 'SAFE_FAILURE') {
                if (($secondParsed['call_id'] ?? null) !== null) {
                    throw new RuntimeException(
                        'RECOVERY_JOURNAL: SECOND_SAFE_FAILURE_HAS_CALL'
                    );
                }

                continue;
            }

            $secondId = $secondParsed['call_id'] ?? null;

            if (
                !is_int($secondId) ||
                $secondId <= (int)$finalMaxId ||
                in_array(
                    $secondId,
                    $priorityJournalState['second_wave_call_ids'],
                    true
                )
            ) {
                throw new RuntimeException(
                    'RECOVERY_JOURNAL: INVALID_SECOND_CALL_ID'
                );
            }

            $priorityJournalState['second_wave_call_ids'][] =
                $secondId;

            $priorityJournalWrite(
                'SECOND_WAVE_COLLECTING',
                'second:'.$secondWorkerId,
                [
                    'call_id' => $secondId,
                    'exit_code' => $secondExit
                ]
            );
        }
$secondManifest = [
                'cycle_id' => $finalPlan['cycle_id'],
                'workers' => $workers,
                'baseline_id' => $finalMaxId,
                'assignments' => $admitted,
                'worker_results' => $secondResults
            ];

            $secondManifestPath = $createFile(
                'dialup-second-wave-gate-',
                $secondManifest
            );

            $secondGateOutput = [];
            $secondGateExit = -1;

            exec(
                '/usr/bin/php '.
                escapeshellarg(
                    '/opt/dialup/priority_postwave_gate_v01_staged.php'
                ).' '.
                escapeshellarg($secondManifestPath).' 2>&1',
                $secondGateOutput,
                $secondGateExit
            );

            foreach ($secondGateOutput as $line) {
                if (strpos($line, 'GATE:') === 0 ||
                    strpos($line, 'REASON:') === 0 ||
                    strpos($line, 'WORKERS_VERIFIED:') === 0 ||
                    strpos($line, 'CALLS_VERIFIED:') === 0) {
                    echo "SECOND_WAVE_".$line."\n";
                }
            }

            echo "SECOND_WAVE_GATE_EXIT_CODE: ".
                $secondGateExit."\n";

            // This staged implementation deliberately fails closed.
            // The guarded Engine returns Exit 3 without a final
            // Worker record, so Gate must reject the wave.
            if ($secondGateExit !== 2 ||
                !in_array(
                    'GATE: BLOCKED',
                    $secondGateOutput,
                    true
                )) {
                throw new RuntimeException(
                    'BLOCKED: Unexpected second-wave Gate result'
                );
            }

            echo "PASS: SECOND WAVE SAFELY BLOCKED\n";
            echo "SECOND_WAVE_AUTHORIZED: NO\n";

            throw new RuntimeException(
                'BLOCKED: Guarded second-wave execution completed; '.
                'Originate remains disabled'
            );
        }

        echo "SECOND_WAVE_AUTHORIZED: NO\n";
        echo "SECOND_WAVE_PREVIEW_ONLY: YES\n";
        echo "SECOND_WAVE_EXECUTION: DISABLED\n";
    }

    echo "SECOND_WAVE: DISABLED\n";
    echo "AMI_ORIGINATE: NOT EXECUTED\n";
    echo "PRODUCTION_FILES: UNCHANGED\n";
        // JOURNAL_SAFE_FINALIZATION_V23
    if ($priorityJournalState !== null) {
        $priorityJournalWrite('CYCLE_COMPLETED');

        if (
            !is_file($priorityJournalFile) ||
            is_link($priorityJournalFile) ||
            !unlink($priorityJournalFile)
        ) {
            throw new RuntimeException(
                'CYCLE_JOURNAL: CLEANUP_FAILED'
            );
        }

        echo "CYCLE_JOURNAL: CLEARED_AFTER_SAFE_COMPLETION\n";
    }
echo "=== STEP 268.50.751 COMPLETE ===\n";

} catch (Throwable $e) {
    echo "FAIL: ".$e->getMessage()."\n";
    exit(1);

} finally {
    if ($previousCycle === false) {
        putenv('DIALUP_PRIORITY_CYCLE');
    } else {
        putenv('DIALUP_PRIORITY_CYCLE='.$previousCycle);
    }

    if ($previousFile === false) {
        putenv('DIALUP_PRIORITY_FILE');
    } else {
        putenv('DIALUP_PRIORITY_FILE='.$previousFile);
    }

    foreach ($temporaryFiles as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
