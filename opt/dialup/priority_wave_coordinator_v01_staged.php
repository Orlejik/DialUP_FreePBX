<?php
// DIALUP_PRIORITY_WAVE_COORDINATOR_V01
// STAGED / PHP 7.4 / PURE LOGIC
// Inputs must be obtained from a trusted execution context.
// No database access, AMI or Originate.

require_once '/opt/dialup/priority_worker_parser_v02_staged.php';
require_once '/opt/dialup/priority_db_reconciliation_v01_staged.php';
require_once '/opt/dialup/priority_fallback_v01_staged.php';

function dialupCoordinatePriorityWave(
    string $cycle,
    array $assignments,
    array $workerOutputs,
    array $newCalls,
    int $baselineId,
    array $queues,
    int $workers,
    int $globalLimit,
    int $globalActive,
    array $unavailableQueues = []
): array {
    $block = function ($reason) {
        return [
            'allowed' => false,
            'reason' => $reason,
            'assignments' => []
        ];
    };

    if (!preg_match('/^[a-f0-9]{32}$/D', $cycle) ||
        $workers < 1 || $workers > 8 ||
        $globalLimit < 1 || $globalLimit > 100 ||
        $globalActive < 0 ||
        $globalActive > $globalLimit ||
        $baselineId < 0) {
        return $block('invalid_context');
    }

    if (!$assignments ||
        count($assignments) !== count($workerOutputs)) {
        return $block('incomplete_wave');
    }

    $queueIds = [];
    $queueActiveTotal = 0;

    foreach ($queues as $q) {
        if (!isset($q['queue_id'], $q['active'], $q['limit']) ||
            !is_int($q['queue_id']) ||
            $q['queue_id'] <= 0 ||
            isset($queueIds[$q['queue_id']]) ||
            !is_int($q['active']) ||
            !is_int($q['limit']) ||
            $q['active'] < 0 ||
            $q['limit'] < 1 ||
            $q['active'] > $q['limit']) {
            return $block('invalid_queue_snapshot');
        }

        $queueIds[$q['queue_id']] = true;
        $queueActiveTotal += $q['active'];
    }

    if ($queueActiveTotal > $globalActive) {
        return $block('inconsistent_active_counts');
    }

    $results = [];
    $completed = [];

    foreach ($assignments as $worker => $queue) {
        if (!is_int($worker) ||
            $worker < 0 || $worker >= $workers ||
            !is_int($queue) ||
            !isset($queueIds[$queue]) ||
            !isset($workerOutputs[$worker])) {
            return $block('invalid_assignment');
        }

        $entry = $workerOutputs[$worker];

        if (!is_array($entry) ||
            !isset($entry['output'], $entry['exit_code']) ||
            !is_string($entry['output']) ||
            !is_int($entry['exit_code'])) {
            return $block('invalid_worker_output');
        }

        $parsed = dialupParseWorkerFinalV02(
            $entry['output'],
            $entry['exit_code'],
            $cycle,
            $worker,
            $workers,
            $queue
        );

        if ($parsed['status'] === 'UNKNOWN' ||
            $parsed['status'] === 'TERMINAL_FAILURE') {
            return $block('unsafe_worker_' . $worker);
        }

        $results[$worker] = $parsed;

        if ($parsed['status'] === 'SUCCESS') {
            $completed[] = $worker;
        }
    }

    foreach ($workerOutputs as $worker => $_) {
        if (!array_key_exists($worker, $assignments)) {
            return $block('unexpected_worker_output');
        }
    }

    $reconciliation = dialupReconcilePriorityCalls(
        $assignments,
        $results,
        $newCalls,
        $baselineId,
        $workers
    );

    if (!$reconciliation['allowed']) {
        return $block(
            'db_' . $reconciliation['reason']
        );
    }

    foreach ($unavailableQueues as $queue) {
        if (!is_int($queue) || !isset($queueIds[$queue])) {
            return $block('invalid_unavailable_queue');
        }
    }

    $plan = dialupPriorityFallback(
        $queues,
        $workers,
        $globalLimit,
        $globalActive,
        $completed,
        $unavailableQueues
    );

    return [
        'allowed' => true,
        'reason' => 'fallback_plan_validated',
        'assignments' => $plan['worker_queue'],
        'verified_calls' => $reconciliation['verified_calls']
    ];
}