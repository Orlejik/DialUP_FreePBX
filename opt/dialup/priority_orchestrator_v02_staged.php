<?php
// PRIORITY ORCHESTRATOR V02
// STAGED / PHP 7.4 / LIVE PLAN
// Never authorizes Originate or second-wave execution.

if (PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    $argv[1] !== '--preview') {
    exit(3);
}

echo "=== STEP 268.50.746 ===\n";
echo "LIVE PLAN ORCHESTRATOR V02 - STAGED\n";

$dialupDir = '/opt/dialup/';

$dependencies = [
    'priority_planner_v07_staged.php' =>
        'e1ad388b50628ecc683afb01414728cd566fc5fb85411b81f9a3992f5a0d9ea8',
    'engine_priority_v10_staged.php' =>
        'a6c3a7af32bdf7da2fb7ccb68f92a202ce90191242fad64b3193cb7dd684e68c',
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

$enginePath = $dialupDir.'engine_priority_v10_staged.php';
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
            $dialupDir.'priority_planner_v07_staged.php'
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

    $results = [];

    if (!$assignments) {
        echo "FIRST_WAVE: SKIPPED_NO_ASSIGNMENTS\n";
    } else {
        echo "FIRST_WAVE: SAFETY_VALIDATION_ONLY\n";

        putenv('DIALUP_PRIORITY_CYCLE='.$cycle);
        putenv('DIALUP_PRIORITY_FILE='.$planPath);

        foreach ($assignments as $worker => $queue) {
            $worker = (int)$worker;
            $queue = (int)$queue;

            echo "CHECK_WORKER=$worker QUEUE=$queue\n";

            $result = dialupCollectWorkerProcessV02(
                [
                    '/usr/bin/php',
                    $enginePath,
                    '--execute-worker',
                    $worker.'/'.$workers
                ],
                $cycle,
                $worker,
                $workers,
                $queue,
                10.0
            );

            echo "WORKER=$worker STATUS=".
                $result['status'].
                " EXIT=".
                ($result['exit_code'] ?? 'UNKNOWN').
                "\n";

            $results[(string)$worker] = [
                'output' => $result['stdout'] ?? '',
                'exit_code' => $result['exit_code'] ?? -1
            ];

            // Any result other than the expected safety
            // refusal is a hard failure in STAGED mode.
            if (($result['exit_code'] ?? null) !== 3 ||
                $result['status'] !== 'UNKNOWN' ||
                $result['retry_worker'] !== false ||
                strpos(
                    (string)($result['stderr'] ?? ''),
                    'STAGED SAFETY: Originate disabled'
                ) === false) {
                throw new RuntimeException(
                    'Unexpected Engine execution result'
                );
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
        if ($gateExit !== 2 ||
            !in_array('GATE: BLOCKED', $gateOutput, true)) {
            throw new RuntimeException(
                'Assigned cycle was not blocked'
            );
        }

        echo "PASS: ASSIGNED CYCLE SAFELY BLOCKED\n";
    }

    echo "SECOND_WAVE: DISABLED\n";
    echo "AMI_ORIGINATE: NOT EXECUTED\n";
    echo "PRODUCTION_FILES: UNCHANGED\n";
    echo "=== STEP 268.50.746 COMPLETE ===\n";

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
