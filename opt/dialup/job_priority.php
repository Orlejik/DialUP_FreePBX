<?php

// Dial Up Job Priority v0.1
// Pure PHP logic. No database writes or AMI actions.

function dialupSortJobs(array $jobs): array
{
    usort($jobs, function ($a, $b) {
        $queueA = (int)$a['group_id'];
        $queueB = (int)$b['group_id'];

        if ($queueA !== $queueB) {
            return $queueA <=> $queueB;
        }

        $retryAtEndA = (int)($a['retry_at_end'] ?? 0);

        // Jobs from the same queue share the same retry_at_end setting.
        if ($retryAtEndA === 1) {
            $priorityA = (int)$a['attempts_today'] > 0 ? 1 : 0;
            $priorityB = (int)$b['attempts_today'] > 0 ? 1 : 0;

            if ($priorityA !== $priorityB) {
                return $priorityA <=> $priorityB;
            }
        }

        return (int)$a['id'] <=> (int)$b['id'];
    });

    return $jobs;
}
