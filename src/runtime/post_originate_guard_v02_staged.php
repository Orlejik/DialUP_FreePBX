<?php
// Dial Up Post-Originate Recovery Guard V01
// Pure safety validation. No database or AMI access.
// PHP 7.4 compatible.

function dialupAssessPostOriginateSafety(
    array $call,
    array $evidence,
    string $amiState,
    string $databaseNow,
    int $minimumAge = 180
): array {

    $reasons = [];

    $required = [
        'id', 'job_id', 'queue_id', 'extension',
        'status', 'result', 'started_at', 'ended_at',
        'answered_at', 'connected_at',
        'action_id', 'reservation_token',
        'age_seconds', 'is_managed',
        'job_status', 'job_group_id',
        'operator_state', 'operator_extension',
        'operator_job_id', 'operator_queue_id',
        'operator_reservation_token', 'pending_count'
    ];

    foreach ($required as $field) {
        if (!array_key_exists($field, $call)) {
            $reasons[] = 'missing_' . $field;
        }
    }

    if ($reasons) {
        return [
            'decision' => 'REQUIRES_REVIEW',
            'reasons' => $reasons
        ];
    }

    $callId = (int)$call['id'];

    if (
        $callId <= 0 ||
        !in_array($call['status'], ['originating', 'ringing'], true)
    ) {
        $reasons[] = 'call_status_not_eligible';
    }

    if (
        $call['result'] !== null ||
        $call['ended_at'] !== null
    ) {
        $reasons[] = 'call_already_completed';
    }

    // A partially processed answered call must never be
    // recovered as BUSY or NO ANSWER.
    if (
        $call['answered_at'] !== null ||
        $call['connected_at'] !== null
    ) {
        $reasons[] = 'answer_or_connection_timestamp_present';
    }

    if ((int)$call['age_seconds'] < $minimumAge) {
        $reasons[] = 'call_too_recent';
    }

    if (
        $call['action_id'] !== "dialup-call-{$callId}" ||
        empty($call['started_at'])
    ) {
        $reasons[] = 'originate_identity_invalid';
    }

    if ((int)$call['is_managed'] !== 1) {
        $reasons[] = 'queue_not_managed';
    }

    if (
        $call['job_status'] !== 'calling' ||
        (string)$call['job_group_id'] !==
            (string)$call['queue_id']
    ) {
        $reasons[] = 'job_state_mismatch';
    }

    if (
        $call['operator_state'] !== 'calling' ||
        (string)$call['operator_extension'] !==
            (string)$call['extension'] ||
        (string)$call['operator_job_id'] !==
            (string)$call['job_id'] ||
        (string)$call['operator_queue_id'] !==
            (string)$call['queue_id']
    ) {
        $reasons[] = 'operator_state_mismatch';
    }

    $token = (string)$call['reservation_token'];
    $operatorToken = (string)$call['operator_reservation_token'];

    if (
        !preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !hash_equals($token, $operatorToken)
    ) {
        $reasons[] = 'reservation_token_mismatch';
    }

    if ((int)$call['pending_count'] !== 0) {
        $reasons[] = 'pending_completion_exists';
    }

    if ($amiState !== 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW') {
        $reasons[] = 'asterisk_channel_state_unsafe';
    }

    $classification = (string)(
        $evidence['classification'] ?? ''
    );

    if (
        !in_array(
            $classification,
            ['EVIDENCE_BUSY', 'EVIDENCE_NO_ANSWER'],
            true
        ) ||
        ($evidence['reason'] ?? '') !== 'cdr_cel_consistent' ||
        (int)($evidence['channels_verified'] ?? 0) < 2
    ) {
        $reasons[] = 'terminal_evidence_insufficient';
    }

    $start = (string)$call['started_at'];
    $end = (string)($evidence['ended_at'] ?? '');

    $datePattern =
        '/^[0-9]{4}-[0-9]{2}-[0-9]{2} ' .
        '[0-9]{2}:[0-9]{2}:[0-9]{2}$/D';

    if (
        !preg_match($datePattern, $start) ||
        !preg_match($datePattern, $end) ||
        !preg_match($datePattern, $databaseNow) ||
        $end < $start ||
        $end > $databaseNow
    ) {
        $reasons[] = 'terminal_time_invalid';
    }

    // Allow Asterisk CDR/CEL recording to settle.
    // Use database time, not PHP server wall-clock time.
    $endTimestamp = strtotime($end);
    $nowTimestamp = strtotime($databaseNow);

    if (
        $endTimestamp === false ||
        $nowTimestamp === false ||
        ($nowTimestamp - $endTimestamp) < 60
    ) {
        $reasons[] = 'terminal_evidence_not_settled';
    }

    if ($reasons) {
        return [
            'decision' => 'REQUIRES_REVIEW',
            'reasons' => array_values(array_unique($reasons))
        ];
    }

    return [
        'decision' => 'EVIDENCE_READY_REQUIRES_LOCKED_RECHECK',
        'result' => $classification === 'EVIDENCE_BUSY'
            ? 'busy'
            : 'no_answer',
        'ended_at' => $end,
        'reasons' => []
    ];
}