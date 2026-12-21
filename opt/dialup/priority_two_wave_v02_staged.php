<?php
// DIALUP_TWO_WAVE_PRIORITY_V02
// STAGED / PURE LOGIC / PHP 7.4
// No database, AMI or Originate operations.

require_once '/opt/dialup/priority_fallback_v01_staged.php';

function dialupBuildSecondWave(
    array $queues,
    array $firstAssignments,
    array $outcomes,
    int $workers,
    int $globalLimit,
    int $globalActive,
    array $unavailableQueues = []
): array {
    $blocked = function (string $reason): array {
        return [
            'allowed' => false,
            'reason' => $reason,
            'assignments' => []
        ];
    };

    if ($workers < 1 || $workers > 8 ||
        $globalLimit < 1 || $globalLimit > 100 ||
        $globalActive < 0 ||
        $globalActive > $globalLimit) {
        return $blocked('invalid_limits');
    }

    $validOutcomes = [
        'success' => true,
        'safe_failure' => true,
        'unknown' => true
    ];

    $excludedWorkers = [];

    foreach ($firstAssignments as $worker => $queueId) {
        $worker = (int)$worker;

        if ($worker < 0 || $worker >= $workers ||
            (int)$queueId <= 0 ||
            !array_key_exists($worker, $outcomes)) {
            return $blocked('incomplete_worker_results');
        }

        $status = $outcomes[$worker];

        if (!is_string($status) ||
            !isset($validOutcomes[$status])) {
            return $blocked('invalid_worker_result');
        }

        if ($status === 'unknown') {
            // Never start a fallback wave while any Originate
            // result remains uncertain.
            return $blocked('unknown_originate_state');
        }

        if ($status === 'success') {
            $excludedWorkers[] = $worker;
        }
    }

    foreach ($outcomes as $worker => $status) {
        if (!array_key_exists($worker, $firstAssignments)) {
            return $blocked('unexpected_worker_result');
        }
    }

    // Queue-wide unavailability must be explicitly established.
    // One worker failure does not prove an entire queue is down.

    $plan = dialupPriorityFallback(
        $queues,
        $workers,
        $globalLimit,
        $globalActive,
        $excludedWorkers,
        $unavailableQueues
    );

    return [
        'allowed' => true,
        'reason' => 'second_wave_ready',
        'assignments' => $plan['worker_queue']
    ];
}