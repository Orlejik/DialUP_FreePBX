<?php
// DIALUP_PRIORITY_FALLBACK_V01
// STAGED / PHP 7.4 / PURE LOGIC
// No database, AMI, Originate or subprocess execution.

require_once '/opt/dialup/priority_dispatch_plan_v03_staged.php';

function dialupPriorityFallback(
    array $queues,
    int $workers,
    int $globalLimit,
    int $activeCalls,
    array $completedWorkers,
    array $unavailableQueues
): array {
    if ($workers < 1 || $workers > 8 ||
        $globalLimit < 1 || $globalLimit > 100 ||
        $activeCalls < 0 ||
        $activeCalls > $globalLimit) {
        throw new InvalidArgumentException('Invalid limits');
    }

    $used = [];

    foreach ($completedWorkers as $worker) {
        $worker = (int)$worker;

        if ($worker < 0 || $worker >= $workers ||
            isset($used[$worker])) {
            throw new InvalidArgumentException(
                'Invalid completed Worker'
            );
        }

        $used[$worker] = true;
    }

    $excludedQueues = array_fill_keys(
        array_map('intval', $unavailableQueues),
        true
    );

    // A completed Worker must never receive another assignment.
    // Preserve original Worker indexes.
    foreach ($queues as &$queue) {
        $id = (int)$queue['queue_id'];

        if (isset($excludedQueues[$id])) {
            $queue['operators'] = 0;
        }

        foreach ($used as $worker => $_) {
            $queue['worker_jobs'][$worker] = 0;
        }
    }

    unset($queue);

    $freeSlots = $globalLimit - $activeCalls;

    $plan = dialupBuildWorkerDispatchPlan(
        $queues,
        $workers,
        $freeSlots
    );

    foreach ($plan['worker_queue'] as $worker => $queue) {
        if (isset($used[$worker])) {
            throw new RuntimeException(
                'Completed Worker was reassigned'
            );
        }
    }

    return $plan;
}