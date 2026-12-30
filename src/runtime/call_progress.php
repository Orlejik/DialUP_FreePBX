<?php

// Dial Up Call Progress v0.1
// Database operations only. No AMI actions or Originate.

function dialupMarkClientAnswered(
    PDO $db,
    int $callId,
    string $token
): bool {
    if ($callId <= 0 || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
        throw new InvalidArgumentException('Invalid call identification');
    }

    $stmt = $db->prepare("
        UPDATE dialup_calls
        SET status = 'client_answered',
            answered_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
          AND reservation_token = ?
          AND status IN ('originating', 'ringing')
          AND answered_at IS NULL
    ");

    $stmt->execute([$callId, $token]);

    return $stmt->rowCount() === 1;
}

function dialupMarkAgentConnected(
    PDO $db,
    int $callId,
    string $token
): bool {
    if ($callId <= 0 || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
        throw new InvalidArgumentException('Invalid call identification');
    }

    $stmt = $db->prepare("
        UPDATE dialup_calls
        SET status = 'agent_connected',
            connected_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
          AND reservation_token = ?
          AND status = 'client_answered'
          AND answered_at IS NOT NULL
          AND connected_at IS NULL
    ");

    $stmt->execute([$callId, $token]);

    return $stmt->rowCount() === 1;
}
