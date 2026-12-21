<?php

// Dial Up Pending Completion v0.1
// PHP 7.4 / MariaDB 5.5.
// Must be called with a PDO connection to the TEST database.
// No AMI, Originate or automatic call completion.

function dialupRecordPendingCompletion(
    PDO $db,
    int $callId,
    string $token,
    string $result
): array {
    $allowed = [
        'completed',
        'no_answer',
        'busy',
        'failed',
        'agent_no_answer'
    ];

    if ($callId <= 0 ||
        !preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !in_array($result, $allowed, true)) {
        throw new InvalidArgumentException(
            'Invalid pending completion parameters'
        );
    }

    $database = $db->query('SELECT DATABASE()')->fetchColumn();

    if ($database !== 'dialup_test_268') {
        throw new RuntimeException(
            'Test module refuses non-test database'
        );
    }

    $db->beginTransaction();

    try {
        $stmt = $db->prepare("
            SELECT reservation_token, status
            FROM dialup_calls
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$call ||
            !hash_equals(
                (string)$call['reservation_token'],
                $token
            )) {
            throw new RuntimeException(
                'Call not found or reservation token mismatch'
            );
        }

        $stmt = $db->prepare("
            SELECT result, reservation_token, applied_at
            FROM dialup_pending_completions
            WHERE call_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            if ($existing['reservation_token'] !== $token ||
                $existing['result'] !== $result) {
                throw new RuntimeException(
                    'Conflicting completion event'
                );
            }

            $db->commit();

            return [
                'success' => true,
                'status' => 'already_recorded',
                'applied' => $existing['applied_at'] !== null
            ];
        }

        if (!in_array($call['status'], [
            'originating',
            'ringing',
            'client_answered',
            'agent_connected'
        ], true)) {
            throw new RuntimeException(
                'Call is not active'
            );
        }

        $stmt = $db->prepare("
            INSERT INTO dialup_pending_completions (
                call_id,
                reservation_token,
                result,
                event_received_at,
                created_at,
                updated_at
            ) VALUES (?, ?, ?, NOW(), NOW(), NOW())
        ");

        $stmt->execute([$callId, $token, $result]);

        $db->commit();

        return [
            'success' => true,
            'status' => 'recorded',
            'applied' => false
        ];

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}
