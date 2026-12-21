<?php
// DIALUP_PRIORITY_DB_RECONCILIATION_V01
// PHP 7.4 / STAGED / READ ONLY
// Never initiates calls or modifies database records.

function dialupReconcilePriorityCalls(
    array $assignments,
    array $results,
    array $newCalls,
    int $baselineId,
    int $workers
): array {
    $block = function ($reason) {
        return ['allowed' => false, 'reason' => $reason];
    };

    if ($baselineId < 0 || $workers < 1 || $workers > 8) {
        return $block('invalid_context');
    }

    if (count($assignments) !== count($results)) {
        return $block('incomplete_results');
    }

    $expected = [];

    foreach ($assignments as $worker => $queue) {
        if (!is_int($worker) || $worker < 0 ||
            $worker >= $workers ||
            !is_int($queue) || $queue <= 0 ||
            !isset($results[$worker])) {
            return $block('invalid_assignment');
        }

        $r = $results[$worker];

        if (!is_array($r) ||
            ($r['worker_id'] ?? null) !== $worker ||
            ($r['worker_count'] ?? null) !== $workers ||
            ($r['status'] ?? null) === 'UNKNOWN' ||
            ($r['status'] ?? null) === 'TERMINAL_FAILURE') {
            return $block('unsafe_worker_result');
        }

        if ($r['status'] === 'SAFE_FAILURE') {
            if (($r['call_id'] ?? null) !== null ||
                ($r['retry_worker'] ?? null) !== true ||
                ($r['queue_id'] ?? null) !== null &&
                $r['queue_id'] !== $queue) {
                return $block('invalid_safe_failure');
            }
            continue;
        }

        if ($r['status'] !== 'SUCCESS' ||
            ($r['queue_id'] ?? null) !== $queue ||
            ($r['retry_worker'] ?? null) !== false ||
            !isset($r['call_id']) ||
            !is_int($r['call_id']) ||
            $r['call_id'] <= $baselineId) {
            return $block('invalid_success');
        }

        if (isset($expected[$r['call_id']])) {
            return $block('duplicate_call_id');
        }

        $expected[$r['call_id']] = [
            'worker' => $worker,
            'queue' => $queue
        ];
    }

    foreach ($results as $worker => $_) {
        if (!array_key_exists($worker, $assignments)) {
            return $block('unexpected_result');
        }
    }

    $seen = [];
    $validStatuses = [
        'reserved', 'originating', 'ringing',
        'client_answered', 'agent_connected',
        'ended', 'failed'
    ];

    foreach ($newCalls as $call) {
        $id = $call['id'] ?? null;
        $jobId = $call['job_id'] ?? null;
        $queue = $call['queue_id'] ?? null;
        $status = $call['status'] ?? null;

        if (!is_int($id) || $id <= $baselineId ||
            isset($seen[$id]) ||
            !isset($expected[$id]) ||
            !is_int($jobId) || $jobId <= 0 ||
            !is_int($queue) ||
            !in_array($status, $validStatuses, true)) {
            return $block('unexpected_or_invalid_call');
        }

        $seen[$id] = true;

        $assignment = $expected[$id];

        if ($queue !== $assignment['queue'] ||
            $jobId % $workers !== $assignment['worker']) {
            return $block('call_assignment_mismatch');
        }
    }

    if (count($seen) !== count($expected)) {
        return $block('missing_call_record');
    }

    return [
        'allowed' => true,
        'reason' => 'db_reconciliation_passed',
        'verified_calls' => count($seen)
    ];
}

function dialupReadPriorityCallSnapshot(
    PDO $db,
    int $baselineId
): array {
    if ($baselineId < 0) {
        throw new InvalidArgumentException('Invalid baseline');
    }

    $stmt = $db->prepare("
        SELECT id, job_id, queue_id, status
        FROM dialup_calls
        WHERE id > ?
        ORDER BY id
    ");

    $stmt->execute([$baselineId]);

    $calls = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $calls[] = [
            'id' => (int)$r['id'],
            'job_id' => (int)$r['job_id'],
            'queue_id' => (int)$r['queue_id'],
            'status' => (string)$r['status']
        ];
    }

    return $calls;
}
