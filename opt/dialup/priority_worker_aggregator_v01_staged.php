<?php
// DIALUP_WORKER_AGGREGATOR_V01
// STAGED / PHP 7.4 / PURE LOGIC
// No AMI, DB writes, Originate or subprocesses.

require_once '/opt/dialup/priority_worker_parser_v01_staged.php';

function dialupAggregateWorkerResults(
    array $assignments,
    array $workerResults,
    int $workerCount
): array {
    $blocked = function (string $reason): array {
        return [
            'allowed' => false,
            'reason' => $reason,
            'outcomes' => [],
            'completed_workers' => [],
            'retry_workers' => []
        ];
    };

    if ($workerCount < 1 || $workerCount > 8) {
        return $blocked('invalid_worker_count');
    }

    foreach ($assignments as $worker => $queue) {
        if (!is_int($worker) ||
            $worker < 0 ||
            $worker >= $workerCount ||
            !is_int($queue) ||
            $queue <= 0) {
            return $blocked('invalid_assignment');
        }
    }

    if (count($assignments) !== count($workerResults)) {
        return $blocked('incomplete_worker_results');
    }

    foreach ($workerResults as $worker => $result) {
        if (!array_key_exists($worker, $assignments) ||
            !is_array($result) ||
            !isset($result['output'], $result['exit_code']) ||
            !is_string($result['output']) ||
            !is_int($result['exit_code'])) {
            return $blocked('unexpected_worker_result');
        }
    }

    $outcomes = [];
    $completed = [];
    $retry = [];

    foreach ($assignments as $worker => $queue) {
        $result = dialupParseWorkerFinal(
            $workerResults[$worker]['output'],
            $workerResults[$worker]['exit_code']
        );

        $status = $result['status'];

        if ($status === 'UNKNOWN' ||
            $status === 'TERMINAL_FAILURE') {
            return $blocked(
                'fallback_blocked_' . strtolower($status)
            );
        }

        if ($status === 'SUCCESS') {
            $outcomes[$worker] = 'success';
            $completed[] = $worker;
        } elseif ($status === 'SAFE_FAILURE') {
            $outcomes[$worker] = 'safe_failure';
            $retry[] = $worker;
        } else {
            return $blocked('unrecognized_status');
        }
    }

    return [
        'allowed' => true,
        'reason' => 'results_validated',
        'outcomes' => $outcomes,
        'completed_workers' => $completed,
        'retry_workers' => $retry
    ];
}