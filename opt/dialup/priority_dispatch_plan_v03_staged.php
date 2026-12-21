<?php
// DIALUP_WORKER_DISPATCH_PLAN_V03
// PHP 7.4 - STAGED
// Pure planning logic. No database or AMI operations.

require_once '/opt/dialup/priority_allocation_v02_staged.php';

function dialupBuildWorkerDispatchPlan(
    array $queues,
    int $workers,
    int $freeSlots
): array {
    $allocation = dialupWorkerAwareAllocate(
        $queues,
        $workers,
        $freeSlots
    );

    $assignments = [];
    $queueCounts = [];
    $usedWorkers = [];

    foreach ($allocation['allocation'] as $queueId => $workerList) {
        foreach ($workerList as $workerId) {
            $workerId = (int)$workerId;

            if ($workerId < 0 ||
                $workerId >= $workers ||
                isset($usedWorkers[$workerId])) {
                throw new RuntimeException(
                    'Invalid or duplicate Worker assignment'
                );
            }

            $usedWorkers[$workerId] = true;
            $assignments[$workerId] = (int)$queueId;

            $queueCounts[$queueId] =
                ($queueCounts[$queueId] ?? 0) + 1;
        }
    }

    if (count($assignments) > $freeSlots ||
        count($assignments) > $workers) {
        throw new RuntimeException(
            'Global dispatch plan limit exceeded'
        );
    }

    ksort($assignments, SORT_NUMERIC);
    ksort($queueCounts, SORT_NUMERIC);

    return [
        'worker_queue' => $assignments,
        'queue_slots' => $queueCounts,
        'planned' => count($assignments),
        'unallocated' => $allocation['remaining']
    ];
}