<?php

require_once '/opt/dialup/call_progress.php';

function dialupHandleProgress(
    PDO $db,
    int $callId,
    string $stage,
    bool $execute = false
): array {
    if ($callId <= 0 ||
        !in_array($stage, ['client_answered', 'agent_connected'], true)) {
        return ['status' => 'invalid_request'];
    }

    $stmt = $db->prepare("
        SELECT id, status, reservation_token, action_id
        FROM dialup_calls
        WHERE id = ?
    ");
    $stmt->execute([$callId]);

    $call = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$call) {
        return ['status' => 'call_not_found'];
    }

    if ($call['action_id'] !== 'dialup-call-' . $callId) {
        return ['status' => 'action_id_mismatch'];
    }

    if (!in_array($call['status'], [
        'originating', 'ringing',
        'client_answered', 'agent_connected'
    ], true)) {
        return ['status' => 'call_not_active'];
    }

    if (!preg_match(
        '/^[a-f0-9]{32}$/D',
        (string)$call['reservation_token']
    )) {
        return ['status' => 'invalid_reservation'];
    }

    if (!$execute) {
        return [
            'status' => 'would_update',
            'stage' => $stage,
            'current_status' => $call['status']
        ];
    }

    if ($stage === 'client_answered') {
        $updated = dialupMarkClientAnswered(
            $db, $callId, $call['reservation_token']
        );
    } else {
        $updated = dialupMarkAgentConnected(
            $db, $callId, $call['reservation_token']
        );
    }

    return [
        'status' => $updated ? 'updated' : 'not_updated',
        'stage' => $stage
    ];
}
