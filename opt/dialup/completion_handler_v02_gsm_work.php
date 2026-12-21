<?php

// Dial Up Completion Handler v0.1
// Default: read-only validation. No automatic execution.

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/call_lifecycle_v04_gsm_work.php';

function dialupHandleCompletion(
    PDO $db,
    int $callId,
    string $result,
    bool $execute = false
): array {
    $allowed = [
        'completed',
        'no_answer',
        'busy',
        'failed',
        'agent_no_answer'
    ];

    if ($callId <= 0 || !in_array($result, $allowed, true)) {
        throw new InvalidArgumentException('Invalid completion request');
    }

    $stmt = $db->prepare("
        SELECT
            id,
            job_id,
            extension,
            reservation_token,
            status
        FROM dialup_calls
        WHERE id = ?
    ");

    $stmt->execute([$callId]);
    $call = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$call) {
        return [
            'success' => false,
            'reason' => 'call_not_found'
        ];
    }

    if (!in_array($call['status'], [
        'originating',
        'ringing',
        'client_answered',
        'agent_connected'
    ], true)) {
        return [
            'success' => false,
            'reason' => 'call_not_active',
            'status' => $call['status']
        ];
    }

    if (!$execute) {
        return [
            'success' => true,
            'mode' => 'simulation',
            'call_id' => $callId,
            'job_id' => $call['job_id'],
            'extension' => $call['extension'],
            'result' => $result,
            'action' => 'would_finish'
        ];
    }

    $finished = dialupFinishCall(
        $db,
        $callId,
        $call['reservation_token'],
        $result
    );

    return [
        'success' => $finished,
        'mode' => 'execute',
        'call_id' => $callId,
        'result' => $result
    ];
}
