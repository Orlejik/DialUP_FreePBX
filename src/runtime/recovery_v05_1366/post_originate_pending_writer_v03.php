<?php
// Dial Up Post-Originate Pending Writer V01
// PHP 7.4 / MariaDB compatible.
//
// Staged library only. Not connected to production services.
// The caller must perform AMI, CDR/CEL and Locked Guard checks.
//
// IMPORTANT:
// - Requires an existing transaction.
// - Does not COMMIT or ROLLBACK.
// - Does not finish calls.
// - Explicit write permission is required.

function dialupValidatePostRecoveryIntent(
    int $callId,
    string $token,
    array $assessment,
    string $expectedUpdatedAt
): array {

    if ($callId <= 0) {
        throw new InvalidArgumentException(
            'Invalid Call ID'
        );
    }

    if (!preg_match('/^[a-f0-9]{32}$/D', $token)) {
        throw new InvalidArgumentException(
            'Invalid reservation token'
        );
    }

    if (
        ($assessment['decision'] ?? '') !==
        'LOCKED_RECHECK_PASSED'
    ) {
        throw new RuntimeException(
            'Locked Guard approval missing'
        );
    }

    $result = (string)($assessment['result'] ?? '');

    if (!in_array($result, ['busy', 'no_answer', 'agent_no_answer'], true)) {
        throw new RuntimeException(
            'Unsupported recovery result'
        );
    }

    $endedAt = (string)($assessment['ended_at'] ?? '');

    $pattern =
        '/^[0-9]{4}-[0-9]{2}-[0-9]{2} ' .
        '[0-9]{2}:[0-9]{2}:[0-9]{2}$/D';

    if (
        !preg_match($pattern, $endedAt) ||
        !preg_match($pattern, $expectedUpdatedAt)
    ) {
        throw new RuntimeException(
            'Invalid recovery timestamps'
        );
    }

    return [
        'call_id' => $callId,
        'reservation_token' => $token,
        'result' => $result,
        'ended_at' => $endedAt,
        'expected_updated_at' => $expectedUpdatedAt
    ];
}

function dialupInsertPostRecoveryPendingLocked(
    PDO $db,
    array $intent,
    bool $explicitWritePermission = false
): array {

    // Fail closed unless the future gated Executor
    // explicitly authorizes this operation.
    if (!$explicitWritePermission) {
        throw new RuntimeException(
            'Post-Originate write permission absent'
        );
    }

    // Independent authorization: direct calls must also
    // respect the Post-Originate activation gate.
    if (
        !function_exists('dialupPostOriginateExecutionGateReady') ||
        !dialupPostOriginateExecutionGateReady()
    ) {
        throw new RuntimeException(
            'Post-Originate recovery gate not enabled'
        );
    }

    if (!$db->inTransaction()) {
        throw new RuntimeException(
            'External transaction required'
        );
    }

    if (
        $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk'
    ) {
        throw new RuntimeException(
            'Unexpected database'
        );
    }

    $callId = (int)($intent['call_id'] ?? 0);
    $token = (string)($intent['reservation_token'] ?? '');
    $result = (string)($intent['result'] ?? '');
    $expectedUpdatedAt = (string)(
        $intent['expected_updated_at'] ?? ''
    );

    if (
        $callId <= 0 ||
        !preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !in_array($result, ['busy', 'no_answer', 'agent_no_answer'], true) ||
        $expectedUpdatedAt === ''
    ) {
        throw new RuntimeException(
            'Invalid recovery intent'
        );
    }

    // Call must be locked before Pending Completion.
    $stmt = $db->prepare("
        SELECT
            id,
            reservation_token,
            action_id,
            status,
            result,
            started_at,
            answered_at,
            connected_at,
            ended_at,
            updated_at
        FROM dialup_calls
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->execute([$callId]);
    $call = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$call ||
        !hash_equals(
            (string)$call['reservation_token'],
            $token
        ) ||
        !(
            $result === 'agent_no_answer'
                ? (
                    $call['status'] === 'client_answered' &&
                    $call['answered_at'] !== null
                )
                : (
                    in_array(
                        $call['status'],
                        ['originating', 'ringing'],
                        true
                    ) &&
                    $call['answered_at'] === null
                )
        ) ||
        $call['action_id'] !== "dialup-call-{$callId}" ||
        $call['started_at'] === null ||
        $call['connected_at'] !== null ||
        $call['ended_at'] !== null ||
        $call['result'] !== null ||
        (string)$call['updated_at'] !== $expectedUpdatedAt
    ) {
        throw new RuntimeException(
            'Call state changed before pending insert'
        );
    }

    // A Listener completion already recorded for this Call
    // must take precedence, even if its result matches.
    $stmt = $db->prepare("
        SELECT call_id
        FROM dialup_pending_completions
        WHERE call_id = ?
        FOR UPDATE
    ");

    $stmt->execute([$callId]);

    if ($stmt->fetchColumn() !== false) {
        throw new RuntimeException(
            'Pending Completion already exists'
        );
    }

    // Transaction remains owned by the caller.
    $stmt = $db->prepare("
        INSERT INTO dialup_pending_completions (
            call_id,
            reservation_token,
            result,
            event_received_at,
            created_at,
            updated_at
        ) VALUES (
            ?, ?, ?, NOW(), NOW(), NOW()
        )
    ");

    $stmt->execute([
        $callId,
        $token,
        $result
    ]);

    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException(
            'Pending Completion insert failed'
        );
    }

    return [
        'status' => 'inserted_in_external_transaction',
        'call_id' => $callId,
        'result' => $result,
        'committed' => false
    ];
}