<?php

// Agent No Answer Recovery Locked Guard V01.
// Pure validation; no database writes or AMI actions.

function dialupAssessAgentRecoveryLocked(
    array $initial,
    array $locked,
    array $evidence,
    string $amiState,
    float $snapshotAgeSeconds
): array {
    $reasons = [];

    $fields = [
        'id', 'job_id', 'queue_id', 'extension',
        'reservation_token', 'action_id', 'status',
        'started_at', 'answered_at', 'connected_at',
        'ended_at', 'result', 'updated_at',
        'age_seconds', 'is_managed',
        'job_status', 'job_group_id',
        'operator_state', 'operator_extension',
        'operator_job_id', 'operator_queue_id',
        'operator_reservation_token', 'pending_count'
    ];

    foreach ($fields as $field) {
        if (!array_key_exists($field, $initial) ||
            !array_key_exists($field, $locked)) {
            $reasons[] = 'missing_' . $field;
        }
    }

    if ($reasons) {
        return [
            'decision' => 'REQUIRES_REVIEW',
            'reasons' => $reasons
        ];
    }

    // Reject changes that occurred after initial assessment.
    foreach ($fields as $field) {
        // Age increases naturally between snapshots.
        // It is not an immutable database field.
        if ($field === 'age_seconds') {
            continue;
        }

        if ((string)$initial[$field] !==
            (string)$locked[$field]) {
            $reasons[] = 'state_changed_' . $field;
        }
    }

    if (
        (int)$locked['age_seconds'] <
        (int)$initial['age_seconds']
    ) {
        $reasons[] = 'age_moved_backwards';
    }

    $id = (int)$locked['id'];

    if ($id <= 0 ||
        $locked['status'] !== 'client_answered' ||
        $locked['action_id'] !== "dialup-call-{$id}" ||
        $locked['started_at'] === null ||
        $locked['answered_at'] === null ||
        $locked['connected_at'] !== null ||
        $locked['ended_at'] !== null ||
        $locked['result'] !== null) {
        $reasons[] = 'invalid_call_lifecycle';
    }

    if ((int)$locked['age_seconds'] < 180) {
        $reasons[] = 'call_too_recent';
    }

    if ((int)$locked['is_managed'] !== 1 ||
        $locked['job_status'] !== 'calling' ||
        (string)$locked['job_group_id'] !==
            (string)$locked['queue_id']) {
        $reasons[] = 'job_or_queue_mismatch';
    }

    if ($locked['operator_state'] !== 'calling' ||
        (string)$locked['operator_extension'] !==
            (string)$locked['extension'] ||
        (string)$locked['operator_job_id'] !==
            (string)$locked['job_id'] ||
        (string)$locked['operator_queue_id'] !==
            (string)$locked['queue_id']) {
        $reasons[] = 'operator_mismatch';
    }

    $token = (string)$locked['reservation_token'];

    if (!preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !hash_equals(
            $token,
            (string)$locked['operator_reservation_token']
        )) {
        $reasons[] = 'reservation_token_mismatch';
    }

    if ((int)$locked['pending_count'] !== 0) {
        $reasons[] = 'pending_completion_exists';
    }

    if ($amiState !== 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW' ||
        !is_finite($snapshotAgeSeconds) ||
        $snapshotAgeSeconds < 0 ||
        $snapshotAgeSeconds > 5) {
        $reasons[] = 'ami_snapshot_unsafe';
    }

    if (($evidence['classification'] ?? '') !==
        'EVIDENCE_AGENT_NO_ANSWER' ||
        ($evidence['reason'] ?? '') !==
        'complete_client_only_call' ||
        (int)($evidence['channels_verified'] ?? 0) !== 3) {
        $reasons[] = 'terminal_evidence_insufficient';
    }

    $end = (string)($evidence['ended_at'] ?? '');

    if (!preg_match(
        '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/D',
        $end
    ) ||
        $end < (string)$locked['answered_at'] ||
        $end < (string)$locked['started_at']) {
        $reasons[] = 'terminal_time_invalid';
    }

    return [
        'decision' => $reasons
            ? 'REQUIRES_REVIEW'
            : 'LOCKED_RECHECK_PASSED',
        'result' => $reasons ? null : 'agent_no_answer',
        'reasons' => array_values(array_unique($reasons))
    ];
}

// DIALUP_AGENT_RECOVERY_TERMINAL_TIME_V02
// Evidence must describe a completed and settled call.
function dialupAgentRecoveryTerminalTimeReady(
    string $terminalTime,
    string $databaseNow
): bool {
    $timezone = new DateTimeZone('UTC');

    $end = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $terminalTime,
        $timezone
    );

    $now = DateTimeImmutable::createFromFormat(
        '!Y-m-d H:i:s',
        $databaseNow,
        $timezone
    );

    if (!$end || !$now ||
        $end->format('Y-m-d H:i:s') !== $terminalTime ||
        $now->format('Y-m-d H:i:s') !== $databaseNow) {
        return false;
    }

    return $now->getTimestamp() -
        $end->getTimestamp() >= 60;
}
