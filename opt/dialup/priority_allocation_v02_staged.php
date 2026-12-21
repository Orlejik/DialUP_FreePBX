<?php
// DIALUP_WORKER_AWARE_PRIORITY_ALLOCATION_V02
// Pure planning logic. PHP 7.4.
// No database, AMI, reservations or calls.

function dialupWorkerAwareAllocate(
    array $queues,
    int $workers,
    int $freeSlots
): array {
    if ($workers < 1 || $workers > 8 ||
        $freeSlots < 0 || $freeSlots > 100) {
        throw new InvalidArgumentException('Invalid limits');
    }

    usort($queues, function ($a, $b) {
        $p = (int)$b['priority'] <=>
             (int)$a['priority'];

        return $p !== 0
            ? $p
            : (int)$a['queue_id'] <=>
              (int)$b['queue_id'];
    });

    $usedWorkers = [];
    $allocation = [];
    $remaining = $freeSlots;

    foreach ($queues as $q) {
        $id = (int)$q['queue_id'];
        $allocation[$id] = [];

        if (empty($q['enabled']) ||
            empty($q['managed']) ||
            empty($q['schedule']) ||
            $remaining === 0) {
            continue;
        }

        $capacity = max(0, min(
            (int)$q['operators'],
            (int)$q['jobs'],
            (int)$q['limit'] - (int)$q['active'],
            $remaining
        ));

        $distribution = $q['worker_jobs'];

        for ($w = 0; $w < $workers && $capacity > 0; $w++) {
            if (isset($usedWorkers[$w]) ||
                (int)($distribution[$w] ?? 0) < 1) {
                continue;
            }

            $usedWorkers[$w] = true;
            $allocation[$id][] = $w;

            $capacity--;
            $remaining--;
        }
    }

    return [
        'allocation' => $allocation,
        'remaining' => $remaining,
        'workers_used' => count($usedWorkers)
    ];
}