<?php

// Dial Up Retry Eligibility v0.1
// Read-only checks. No Originate or database writes.

function dialupCheckRetryEligibility(
    PDO $db,
    int $jobId
): array {
    if ($jobId <= 0) {
        throw new InvalidArgumentException('Invalid job ID');
    }

    $stmt = $db->prepare("
        SELECT id, status, attempts_today
        FROM dialup_jobs
        WHERE id = ?
    ");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$job || $job['status'] !== 'pending') {
        return ['eligible' => false, 'reason' => 'job_not_pending'];
    }

    // Never start another attempt while any previous call is unfinished.
    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM dialup_calls
        WHERE job_id = ?
          AND status IN (
              'reserved',
              'originating',
              'ringing',
              'client_answered',
              'agent_connected'
          )
    ");
    $stmt->execute([$jobId]);

    if ((int)$stmt->fetchColumn() > 0) {
        return [
            'eligible' => false,
            'reason' => 'unfinished_call_exists'
        ];
    }
    if ((int)$job['attempts_today'] === 0) {
        return ['eligible' => true, 'reason' => 'first_attempt'];
    }

    $stmt = $db->prepare("
        SELECT status, result
        FROM dialup_calls
        WHERE job_id = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([$jobId]);
    $lastCall = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$lastCall) {
        return ['eligible' => false, 'reason' => 'missing_call_history'];
    }

    if ($lastCall['status'] !== 'failed') {
        return ['eligible' => false, 'reason' => 'last_call_not_failed'];
    }

    $retryableResults = [
        'no_answer',
        'busy',
        'agent_no_answer'
    ];

    if (!in_array($lastCall['result'], $retryableResults, true)) {
        return ['eligible' => false, 'reason' => 'result_not_retryable'];
    }

    return [
        'eligible' => true,
        'reason' => 'known_retryable_result',
        'last_result' => $lastCall['result']
    ];
}
