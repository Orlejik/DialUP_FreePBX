<?php
// DIALUP_PRIORITY_WORKER_COLLECTOR_V02
// STAGED / PHP 7.4
// Bounded process execution; no Originate authorization.

require_once '/opt/dialup/priority_worker_parser_v02_staged.php';

function dialupCollectWorkerProcessV02(
    array $command,
    string $cycle,
    int $worker,
    int $workers,
    int $queue,
    float $timeoutSeconds = 10.0
): array {
    $unknown = function (string $reason): array {
        return [
            'status' => 'UNKNOWN',
            'retry_worker' => false,
            'reason' => $reason,
            'call_id' => null
        ];
    };

    if (!$command ||
        $command[0] !== '/usr/bin/php' ||
        count($command) < 2 ||
        $timeoutSeconds < 0.1 ||
        $timeoutSeconds > 120.0) {
        return $unknown('invalid_execution_context');
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $pipes = [];
    $proc = proc_open($command, $descriptors, $pipes);

    if (!is_resource($proc)) {
        return $unknown('process_start_failed');
    }

    fclose($pipes[0]);

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + $timeoutSeconds;
    $reason = null;
    $exitCode = null;
    $open = [1 => true, 2 => true];

    while (true) {
        $status = proc_get_status($proc);

        if (!$status['running'] && $exitCode === null) {
            $exitCode = $status['exitcode'];
        }

        if (!$status['running'] && !$open[1] && !$open[2]) {
            break;
        }

        if (microtime(true) >= $deadline) {
            $reason = 'worker_timeout';
            break;
        }

        $read = [];

        foreach ([1, 2] as $i) {
            if ($open[$i]) {
                $read[] = $pipes[$i];
            }
        }

        if (!$read) {
            usleep(10000);
            continue;
        }

        $write = null;
        $except = null;

        $selected = @stream_select(
            $read, $write, $except, 0, 100000
        );

        if ($selected === false) {
            $reason = 'stream_select_failed';
            break;
        }

        foreach ($read as $stream) {
            $index = $stream === $pipes[1] ? 1 : 2;
            $chunk = fread($stream, 8192);

            if ($chunk === false) {
                $reason = 'stream_read_failed';
                break 2;
            }

            if ($index === 1) {
                $stdout .= $chunk;
            } else {
                $stderr .= $chunk;
            }

            if (strlen($stdout) + strlen($stderr) > 1048576) {
                $reason = 'worker_output_limit';
                break 2;
            }

            if (feof($stream)) {
                $open[$index] = false;
            }
        }
    }

    if ($reason !== null) {
        proc_terminate($proc, 9);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);

    $closedExit = proc_close($proc);

    if ($reason !== null) {
        return $unknown($reason);
    }

    if ($exitCode === null || $exitCode < 0) {
        $exitCode = $closedExit;
    }

    if ($exitCode < 0) {
        return $unknown('process_exit_unknown');
    }

    $parsed = dialupParseWorkerFinalV02(
        $stdout,
        $exitCode,
        $cycle,
        $worker,
        $workers,
        $queue
    );

    return [
        'status' => $parsed['status'],
        'retry_worker' => $parsed['retry_worker'],
        'reason' => $parsed['reason'],
        'call_id' => $parsed['call_id'] ?? null,
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'worker_id' => $worker,
        'queue_id' => $queue
    ];
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

echo "=== STEP 268.50.736 ===\n";
echo "BOUNDED WORKER COLLECTOR V02\n";

$cycle = str_repeat('a', 32);

$record = [
    'protocol' => 2,
    'cycle_id' => $cycle,
    'worker_id' => 0,
    'worker_count' => 5,
    'queue_id' => 104,
    'call_id' => null,
    'status' => 'SAFE_FAILURE',
    'retry_worker' => true,
    'reason' => 'scan_exhausted_without_dispatch'
];

$line = 'DIALUP_WORKER_FINAL_V02 ' .
    json_encode($record) . "\n";

$tests = [
    'VALID_RESULT' => [
        'echo '.var_export($line, true).';',
        2.0,
        'SAFE_FAILURE'
    ],
    'STDERR_BACKPRESSURE' => [
        'fwrite(STDERR,str_repeat("X",200000));'.
        'echo '.var_export($line, true).';',
        3.0,
        'SAFE_FAILURE'
    ],
    'TIMEOUT' => [
        'usleep(1500000);',
        0.3,
        'UNKNOWN'
    ],
    'MALFORMED_RESULT' => [
        'echo "invalid";',
        2.0,
        'UNKNOWN'
    ]
];

$passed = 0;

foreach ($tests as $name => $test) {
    $result = dialupCollectWorkerProcessV02(
        ['/usr/bin/php', '-r', $test[0]],
        $cycle, 0, 5, 104, $test[1]
    );

    $ok = $result['status'] === $test[2];

    if ($name === 'TIMEOUT') {
        $ok = $ok &&
            $result['reason'] === 'worker_timeout' &&
            $result['retry_worker'] === false;
    }

    echo ($ok ? 'PASS: ' : 'FAIL: ') .
        $name . ' => ' . $result['status'] .
        ' / ' . $result['reason'] . "\n";

    if ($ok) {
        $passed++;
    }
}

echo "TESTS PASSED: $passed/".count($tests)."\n";
echo "SHA256: ".hash_file('sha256', __FILE__)."\n";
echo "PRODUCTION WORKERS: NOT EXECUTED\n";
echo "DATABASE: NOT ACCESSED\n";
echo "AMI: NOT ACCESSED\n";
echo "ORIGINATE: NOT EXECUTED\n";
echo "PRODUCTION: UNCHANGED\n";
echo "=== STEP 268.50.736 COMPLETE ===\n";

exit($passed === count($tests) ? 0 : 1);
