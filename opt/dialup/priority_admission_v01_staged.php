<?php
// DIALUP_PRIORITY_ADMISSION_V01
// PHP 7.4 compatible.
// Pure decision logic. No DB writes, AMI or Originate.

function dialupPriorityAllocate(
    array $queues,
    int $globalLimit,
    int $globalActive
): array {
    if ($globalLimit < 1 || $globalLimit > 100 ||
        $globalActive < 0) {
        throw new InvalidArgumentException(
            'Invalid global concurrency limits'
        );
    }

    $remaining = max(0, $globalLimit - $globalActive);

    usort($queues, function ($a, $b) {
        $priority = (int)$b['priority'] <=>
                    (int)$a['priority'];

        return $priority !== 0
            ? $priority
            : (int)$a['queue_id'] <=>
              (int)$b['queue_id'];
    });

    $allocation = [];

    foreach ($queues as $queue) {
        $id = (int)$queue['queue_id'];

        $ready =
            !empty($queue['enabled']) &&
            !empty($queue['managed']) &&
            !empty($queue['within_schedule']) &&
            (int)$queue['available_operators'] > 0;

        $capacity = $ready
            ? max(0, min(
                (int)$queue['eligible_jobs'],
                (int)$queue['available_operators'],
                (int)$queue['max_active_calls'] -
                    (int)$queue['active_calls'],
                $remaining
            ))
            : 0;

        $allocation[$id] = [
            'priority' => (int)$queue['priority'],
            'allocated' => $capacity,
            'candidate' => $ready &&
                (int)$queue['eligible_jobs'] > 0
        ];

        $remaining -= $capacity;
    }

    return [
        'allocation' => $allocation,
        'unallocated' => $remaining
    ];
}

function dialupPriorityCheckAdmission(
    array $allocation,
    int $queueId,
    int $alreadyAdmitted
): array {
    if (!isset($allocation[$queueId])) {
        return [
            'allowed' => false,
            'reason' => 'queue_not_in_plan'
        ];
    }

    $limit = (int)$allocation[$queueId]['allocated'];

    if ($alreadyAdmitted >= $limit) {
        return [
            'allowed' => false,
            'reason' => 'priority_allocation_exhausted'
        ];
    }

    return [
        'allowed' => true,
        'reason' => 'priority_allocation_available'
    ];
}
