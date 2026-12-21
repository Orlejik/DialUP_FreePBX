<?php
// DIALUP_PRIORITY_WORKER_RESULT_V01
// PHP 7.4 / STAGED / PURE LOGIC
// No database, AMI, Originate or subprocess execution.

function dialupClassifyWorkerResult(array $result): array
{
    $success = $result['success'] ?? null;
    $reason = $result['reason'] ?? null;
    $callId = $result['call_id'] ?? null;

    if (!is_bool($success)) {
        return [
            'status' => 'UNKNOWN',
            'retry_worker' => false,
            'reason' => 'missing_or_invalid_success'
        ];
    }

    if ($success === true) {
        if (is_numeric($callId) &&
            (int)$callId > 0 &&
            ($result['status'] ?? null) === 'originate_accepted') {
            return [
                'status' => 'SUCCESS',
                'retry_worker' => false,
                'reason' => 'originate_accepted'
            ];
        }

        return [
            'status' => 'UNKNOWN',
            'retry_worker' => false,
            'reason' => 'unverified_success'
        ];
    }

    // Once a Call has been created, a failure cannot
    // automatically authorize another attempt.
    if ($callId !== null) {
        if ($reason === 'originate_rejected' &&
            is_numeric($callId) &&
            (int)$callId > 0) {
            return [
                'status' => 'TERMINAL_FAILURE',
                'retry_worker' => false,
                'reason' => 'originate_rejected'
            ];
        }

        return [
            'status' => 'UNKNOWN',
            'retry_worker' => false,
            'reason' => 'post_reservation_uncertain'
        ];
    }

    $safeReasons = [
        'operator_reserved',
        'job_not_pending',
        'retry_not_eligible',
        'retry_not_due',
        'queue_concurrency_limit',
        'global_concurrency_limit',
        'queue_disabled',
        'outside_calling_schedule',
        'attempts_limit_reached'
    ];

    if (is_string($reason) &&
        in_array($reason, $safeReasons, true)) {
        return [
            'status' => 'SAFE_FAILURE',
            'retry_worker' => true,
            'reason' => $reason
        ];
    }

    return [
        'status' => 'UNKNOWN',
        'retry_worker' => false,
        'reason' => 'unclassified_failure'
    ];
}