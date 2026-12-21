<?php
// DIALUP_PRIORITY_WORKER_COLLECTOR_V01
// PHP 7.4 / STAGED
// Collects process output and exit status.
// Does not authorize Originate or fallback.

require_once '/opt/dialup/priority_worker_parser_v02_staged.php';

function dialupCollectWorkerProcess(
    array $command,
    string $cycle,
    int $worker,
    int $workers,
    int $queue
): array {
    $unknown = function ($reason) {
        return [
            'status' => 'UNKNOWN',
            'retry_worker' => false,
            'reason' => $reason
        ];
    };

    if (!$command ||
        $command[0] !== '/usr/bin/php' ||
        count($command) < 2) {
        return $unknown('invalid_command');
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $pipes = [];

    $process = proc_open(
        $command,
        $descriptors,
        $pipes
    );

    if (!is_resource($process)) {
        return $unknown('process_start_failed');
    }

    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    if ($stdout === false ||
        $stderr === false ||
        strlen($stdout) > 1048576 ||
        strlen($stderr) > 1048576 ||
        $exitCode < 0) {
        return $unknown('process_capture_failed');
    }

    $result = dialupParseWorkerFinalV02(
        $stdout,
        $exitCode,
        $cycle,
        $worker,
        $workers,
        $queue
    );

    return [
        'status' => $result['status'],
        'retry_worker' => $result['retry_worker'],
        'reason' => $result['reason'],
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
        'call_id' => $result['call_id'] ?? null,
        'worker_id' => $worker,
        'queue_id' => $queue
    ];
}