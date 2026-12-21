<?php
// PRIORITY ORCHESTRATOR V01 - STAGED
// Integration of Engine, Collector and DB Gate.
// Real Originate and second-wave execution are prohibited.

if (PHP_SAPI !== 'cli' || $argc !== 2 || $argv[1] !== '--self-test') {
    exit(3);
}

echo "=== STEP 268.50.742 ===\n";
echo "UNIFIED STAGED ORCHESTRATOR V01\n";

$dialupDir = '/opt/dialup/';

$dependencies = [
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
    if (!is_file($dialupDir.$name) ||
        hash_file('sha256', $dialupDir.$name) !== $hash) {
        exit("BLOCKED: Dependency mismatch: $name\n");
    }
}

$engine = $dialupDir.'engine_priority_v10_staged.php';
$engineSource = file_get_contents($engine);

$guardPosition = strpos(
    $engineSource,
    'STAGED SAFETY: Originate disabled'
);

$callPosition = strpos(
    $engineSource,
    'dialupLiveTest('
);

if ($guardPosition === false ||
    $callPosition === false ||
    $guardPosition > $callPosition) {
    exit("BLOCKED: Engine safety guard not verified\n");
}

require_once $dialupDir.'priority_plan_transport_v01_staged.php';
require_once $dialupDir.'priority_worker_collector_v02_staged.php';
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

$temporary = [];
$previousCycle = getenv('DIALUP_PRIORITY_CYCLE');
$previousFile = getenv('DIALUP_PRIORITY_FILE');

try {
    $settings = $db->query("
        SELECT parallel_enabled,max_workers,max_active_calls
        FROM dialup_dispatch_settings
        WHERE id=1
    ")->fetch();

    if (!$settings ||
        (int)$settings['parallel_enabled'] !== 1 ||
        (int)$settings['max_workers'] !== 5 ||
        (int)$settings['max_active_calls'] !== 5) {
        throw new RuntimeException('Unexpected dispatch configuration');
    }

    $queueExists = (int)$db->query("
        SELECT COUNT(*)
        FROM dialup_queue_dispatch_settings
        WHERE queue_id=104
    ")->fetchColumn();

    if ($queueExists !== 1) {
        throw new RuntimeException('Queue 104 configuration missing');
    }

    $baseline = (int)$db->query("
        SELECT COALESCE(MAX(id),0)
        FROM dialup_calls
    ")->fetchColumn();

    $active = (int)$db->query("
        SELECT COUNT(*)
        FROM dialup_calls
        WHERE status NOT IN ('ended','failed')
    ")->fetchColumn();

    if ($active !== 0) {
        throw new RuntimeException('Active Calls detected: test blocked');
    }

    echo "PASS: DEPENDENCIES AND ENGINE GUARD\n";
    echo "PASS: DATABASE PRECHECK\n";
    echo "BASELINE_CALL_ID: $baseline\n";

    $makeFile = function (string $prefix, array $data)
        use (&$temporary): string {

        $path = tempnam('/run', $prefix);

        if ($path === false) {
            throw new RuntimeException('Temporary file creation failed');
        }

        $temporary[] = $path;
        chmod($path, 0600);

        $json = json_encode($data, JSON_THROW_ON_ERROR);

        if (file_put_contents($path, $json, LOCK_EX) !== strlen($json)) {
            throw new RuntimeException('Temporary file write failed');
        }

        return $path;
    };

    $runGate = function (array $manifest) use (
        $makeFile, $dialupDir
    ): array {
        $path = $makeFile('dialup-orch-gate-', $manifest);

        $output = [];
        $rc = -1;

        exec(
            '/usr/bin/php '.
            escapeshellarg(
                $dialupDir.'priority_postwave_gate_v01_staged.php'
            ).' '.
            escapeshellarg($path).' 2>&1',
            $output,
            $rc
        );

        return [
            'exit' => $rc,
            'output' => implode("\n", $output)
        ];
    };

    // SCENARIO 1: Empty first wave.
    $cycle1 = bin2hex(random_bytes(16));

    $emptyManifest = [
        'cycle_id' => $cycle1,
        'workers' => 5,
        'baseline_id' => $baseline,
        'assignments' => [],
        'worker_results' => []
    ];

    $emptyGate = $runGate($emptyManifest);

    if ($emptyGate['exit'] !== 0 ||
        strpos($emptyGate['output'], 'GATE: VERIFIED') === false ||
        strpos(
            $emptyGate['output'],
            'SECOND_WAVE_AUTHORIZED: NO'
        ) === false) {
        throw new RuntimeException(
            'Empty-cycle gate failed: '.$emptyGate['output']
        );
    }

    echo "PASS: EMPTY PLAN -> GATE VERIFIED\n";
    echo "PASS: EMPTY PLAN -> NO WORKER EXECUTION\n";

    // SCENARIO 2: Valid assignment to the real STAGED Engine.
    // The Engine must stop at its existing safety guard.
    $cycle2 = bin2hex(random_bytes(16));
    $now = time();

    $plan = [
        'version' => 1,
        'cycle_id' => $cycle2,
        'created_at' => $now,
        'expires_at' => $now + 30,
        'workers' => 5,
        'global_limit' => 5,
        'assignments' => [0 => 104]
    ];

    $check = dialupValidatePriorityPlan(
        $plan, $cycle2, 5, 5, $now
    );

    if (!$check['valid']) {
        throw new RuntimeException('Priority plan validation failed');
    }

    $planPath = $makeFile('dialup-orch-plan-', $plan);

    putenv('DIALUP_PRIORITY_CYCLE='.$cycle2);
    putenv('DIALUP_PRIORITY_FILE='.$planPath);

    $result = dialupCollectWorkerProcessV02(
        [
            '/usr/bin/php',
            $engine,
            '--execute-worker',
            '0/5'
        ],
        $cycle2,
        0,
        5,
        104,
        10.0
    );

    $exitCode = $result['exit_code'] ?? null;
    $stderr = (string)($result['stderr'] ?? '');

    echo "ENGINE_EXIT_CODE: ".
        ($exitCode === null ? 'UNKNOWN' : $exitCode)."\n";
    echo "COLLECTOR_STATUS: ".$result['status']."\n";

    if ($exitCode !== 3 ||
        $result['status'] !== 'UNKNOWN' ||
        $result['retry_worker'] !== false ||
        strpos($stderr, 'STAGED SAFETY: Originate disabled') === false) {
        throw new RuntimeException(
            'Engine did not stop at the expected safety guard'
        );
    }

    echo "PASS: VALID PLAN -> ENGINE SAFETY BLOCK\n";
    echo "PASS: COLLECTOR -> UNKNOWN / NO RETRY\n";

    $assignedManifest = [
        'cycle_id' => $cycle2,
        'workers' => 5,
        'baseline_id' => $baseline,
        'assignments' => ['0' => 104],
        'worker_results' => [
            '0' => [
                'output' => $result['stdout'] ?? '',
                'exit_code' => $exitCode
            ]
        ]
    ];

    $blockedGate = $runGate($assignedManifest);

    echo "GATE_EXIT_CODE: ".$blockedGate['exit']."\n";

    foreach (explode("\n", $blockedGate['output']) as $line) {
        if (strpos($line, 'GATE:') === 0 ||
            strpos($line, 'REASON:') === 0) {
            echo $line."\n";
        }
    }

    if ($blockedGate['exit'] !== 2 ||
        strpos($blockedGate['output'], 'GATE: BLOCKED') === false ||
        strpos(
            $blockedGate['output'],
            'REASON: unsafe_worker_result_0'
        ) === false) {
        throw new RuntimeException(
            'Post-Wave Gate failed: '.$blockedGate['output']
        );
    }

    echo "PASS: REAL ENGINE -> COLLECTOR -> GATE BLOCKED\n";

    $finalId = (int)$db->query("
        SELECT COALESCE(MAX(id),0)
        FROM dialup_calls
    ")->fetchColumn();

    if ($finalId !== $baseline) {
        throw new RuntimeException(
            'Call records changed during test'
        );
    }

    echo "PASS: NO NEW CALL RECORDS\n";
    echo "SECOND_WAVE: NOT EXECUTED\n";
    echo "ORIGINATE: NOT EXECUTED\n";
    echo "DATABASE_WRITES_BY_TEST: NONE\n";
    echo "PRODUCTION: UNCHANGED\n";
    echo "=== STEP 268.50.742 COMPLETE ===\n";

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

    foreach ($temporary as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
