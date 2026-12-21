<?php
// Dial Up Stale Call Policy V01
// Pure classification only. No DB writes or AMI actions.

function dialupClassifyStaleCall(
    array $row,
    ?array $assessment,
    int $threshold = 180
): string {
    if ($assessment === null) {
        return 'REQUIRES_REVIEW';
    }

    $state = (string)($assessment['reconciliation_state'] ?? '');

    if ($state === 'ACTIVE_CHANNELS_FOUND') {
        return 'ACTIVE_DO_NOT_TOUCH';
    }

    if (!in_array($state, [
        'RESERVATION_REQUIRES_REVIEW',
        'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW'
    ], true)) {
        return 'REQUIRES_REVIEW';
    }

    if (($row['pending_result'] ?? null) !== null) {
        return ($row['pending_applied_at'] ?? null) === null
            ? 'PENDING_COMPLETION_CHECK'
            : 'REQUIRES_REVIEW';
    }

    $age = max(0, (int)($row['age_seconds'] ?? 0));

    if ($age < $threshold) {
        return 'WAIT_RECENT';
    }

    if (
        ($row['status'] ?? '') === 'reserved' &&
        empty($row['action_id']) &&
        ($row['job_status'] ?? '') === 'reserved' &&
        ($row['operator_state'] ?? '') === 'reserved'
    ) {
        return 'PRE_DISPATCH_REVIEW_CANDIDATE';
    }

    return 'REQUIRES_REVIEW';
}
