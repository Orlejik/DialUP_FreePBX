<?php
// STAGED integration test. Synthetic workers only.
// No production Engine, AMI, Originate or database writes.

echo "=== STEP 268.50.731 ===\n";
echo "COLLECTOR + POST-WAVE GATE INTEGRATION\n";

$files = [
    '/opt/dialup/priority_worker_collector_v01_staged.php'
        => '2cfb2b2709e831efdee7fea22a86e7e437d21ad6f67f1f4ee2527a0d806b17bf',
    '/opt/dialup/priority_postwave_gate_v01_staged.php'
        => 'a2151819c7eeaf42e920e5e8c448f391c0ee5b435c78ecc0e2e25eba0c637f5d'
];

foreach ($files as $file => $hash) {
    if (!is_file($file) || hash_file('sha256', $file) !== $hash) {
        exit("BLOCKED: Dependency mismatch: $file\n");
    }
}

require_once '/opt/dialup/priority_worker_collector_v01_staged.php';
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

$db->beginTransaction();

try {
    $settings = $db->query("
        SELECT parallel_enabled,max_workers
        FROM dialup_dispatch_settings
        WHERE id=1
    ")->fetch();

    if (!$settings ||
        (int)$settings['parallel_enabled'] !== 1 ||
        (int)$settings['max_workers'] !== 5) {
        throw new RuntimeException('Unexpected dispatch settings');
    }

    $queue = $db->query("
        SELECT queue_id
        FROM dialup_queue_dispatch_settings
        ORDER BY queue_id
        LIMIT 1
    ")->fetchColumn();

    if ($queue === false) {
        throw new RuntimeException('No configured queue');
    }

    $queue = (int)$queue;

    $baseline = (int)$db->query("
        SELECT COALESCE(MAX(id),0)
        FROM dialup_calls
    ")->fetchColumn();

    $db->rollBack();

    echo "PASS: DATABASE READ\n";
    echo "QUEUE: $queue (synthetic assignment only)\n";
    echo "BASELINE_CALL_ID: $baseline\n";

    $cycle = bin2hex(random_bytes(16));
    $passed = 0;

    $tests = [
        'SAFE_FAILURE' => [
            'status'=>'SAFE_FAILURE',
            'reason'=>'scan_exhausted_without_dispatch',
            'expectedExit'=>0,
            'expectedGate'=>'VERIFIED'
        ],
        'MALFORMED_RESULT' => [
            'status'=>'MALFORMED',
            'reason'=>'invalid_json',
            'expectedExit'=>2,
            'expectedGate'=>'BLOCKED'
        ]
    ];

    foreach ($tests as $name => $test) {
        $record = [
            'protocol'=>2,
            'cycle_id'=>$cycle,
            'worker_id'=>0,
            'worker_count'=>5,
            'queue_id'=>$queue,
            'call_id'=>null,
            'status'=>$test['status'],
            'retry_worker'=>true,
            'reason'=>$test['reason']
        ];

        $output = $name === 'MALFORMED_RESULT'
            ? "DIALUP_WORKER_FINAL_V02 {invalid-json}\n"
            : "DIALUP_WORKER_FINAL_V02 " .
                json_encode($record) . "\n";

        $childCode = 'echo ' .
            var_export($output, true) .
            '; exit(0);';

        $collected = dialupCollectWorkerProcess(
            ['/usr/bin/php','-r',$childCode],
            $cycle,
            0,
            5,
            $queue
        );

        $manifest = [
            'cycle_id'=>$cycle,
            'workers'=>5,
            'baseline_id'=>$baseline,
            'assignments'=>['0'=>$queue],
            'worker_results'=>[
                '0'=>[
                    'output'=>$collected['stdout'] ?? '',
                    'exit_code'=>$collected['exit_code'] ?? -1
                ]
            ]
        ];

        $path = tempnam('/run', 'dialup-gate-');

        if ($path === false) {
            throw new RuntimeException('Cannot create manifest');
        }

        try {
            chmod($path, 0600);

            if (file_put_contents(
                $path,
                json_encode($manifest, JSON_THROW_ON_ERROR)
            ) === false) {
                throw new RuntimeException('Cannot write manifest');
            }

            $command = [
                '/usr/bin/php',
                '/opt/dialup/priority_postwave_gate_v01_staged.php',
                $path
            ];

            $proc = proc_open(
                $command,
                [
                    0=>['pipe','r'],
                    1=>['pipe','w'],
                    2=>['pipe','w']
                ],
                $pipes
            );

            if (!is_resource($proc)) {
                throw new RuntimeException('Cannot start gate');
            }

            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($proc);

        } finally {
            unlink($path);
        }

        $expectedStatus = $name === 'SAFE_FAILURE'
            ? 'SAFE_FAILURE' : 'UNKNOWN';

        $ok = $collected['status'] === $expectedStatus
            && $exitCode === $test['expectedExit']
            && strpos(
                $stdout,
                'GATE: '.$test['expectedGate']
            ) !== false
            && (
                (strpos(
                    $stdout,
                    'SECOND_WAVE_AUTHORIZED: NO'
                ) !== false)
                === ($name === 'SAFE_FAILURE')
            );

        // For blocked results, the gate exits before the authorization line.
        if ($name === 'MALFORMED_RESULT') {
            $ok = $collected['status'] === 'UNKNOWN'
                && $exitCode === 2
                && strpos($stdout, 'GATE: BLOCKED') !== false
                && strpos($stdout, 'GATE: VERIFIED') === false;
        }

        echo ($ok ? 'PASS: ' : 'FAIL: ') .
            $name .
            ' COLLECTOR='.$collected['status'] .
            ' GATE_EXIT='.$exitCode . "\n";

        if (!$ok) {
            echo "GATE_STDOUT: $stdout\n";
            echo "GATE_STDERR: $stderr\n";
        } else {
            $passed++;
        }
    }

    echo "TESTS PASSED: $passed/2\n";
    echo "REAL PRODUCTION WORKERS: 0\n";
    echo "SECOND WAVE: NOT EXECUTED\n";
    echo "DATABASE WRITES: NONE\n";
    echo "AMI: NOT ACCESSED\n";
    echo "ORIGINATE: NOT EXECUTED\n";
    echo "PRODUCTION: UNCHANGED\n";
    echo "=== CHECK COMPLETE ===\n";

    exit($passed === 2 ? 0 : 1);

} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    fwrite(STDERR, "FAIL: ".$e->getMessage()."\n");
    exit(1);
}
