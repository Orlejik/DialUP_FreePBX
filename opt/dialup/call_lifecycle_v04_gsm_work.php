<?php

// Dial Up call lifecycle.
// PHP 7.4 / MariaDB 5.5 compatible.

function dialupOriginateRejected(
    PDO $db,
    int $callId,
    string $token
): bool {
    $db->beginTransaction();

    try {
        $stmt = $db->prepare("
            SELECT job_id, extension, status
            FROM dialup_calls
            WHERE id = ?
              AND reservation_token = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId, $token]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$call || $call['status'] !== 'originating') {
            $db->rollBack();
            return false;
        }

        $stmt = $db->prepare("
            DELETE FROM dialup_operator_state
            WHERE extension = ?
              AND job_id = ?
              AND reservation_token = ?
              AND state = 'reserved'
        ");
        $stmt->execute([
            $call['extension'],
            $call['job_id'],
            $token
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Operator reservation not released'
            );
        }

        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = 'pending',
                updated_at = NOW()
            WHERE id = ?
              AND status = 'reserved'
        ");
        $stmt->execute([$call['job_id']]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Job reservation not released'
            );
        }

        $stmt = $db->prepare("
            UPDATE dialup_calls
            SET status = 'failed',
                result = 'originate_rejected',
                ended_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
              AND reservation_token = ?
              AND status = 'originating'
        ");
        $stmt->execute([$callId, $token]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Call failure update failed'
            );
        }

        // Release GSM capacity after confirmed AMI Originate rejection.
        // Legacy calls without a GSM reservation are supported.
        $gsmStmt = $db->prepare("
            UPDATE dialup_channel_reservations
            SET state = 'released',
                released_at = NOW(),
                updated_at = NOW()
            WHERE call_id = ?
              AND state IN ('reserved', 'active')
        ");

        $gsmStmt->execute([$callId]);

        if ($gsmStmt->rowCount() > 1) {
            throw new RuntimeException(
                'Unexpected GSM reservation count'
            );
        }

        $db->commit();
        return true;

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function dialupOriginateAccepted(
    PDO $db,
    int $callId,
    string $token
): bool {
    $db->beginTransaction();

    try {
        $stmt = $db->prepare("
            SELECT job_id, extension, status
            FROM dialup_calls
            WHERE id = ?
              AND reservation_token = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId, $token]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$call || !in_array($call['status'], [
            'originating',
            'ringing',
            'client_answered',
            'agent_connected'
        ], true)) {
            $db->rollBack();
            return false;
        }

        // Idempotency check for repeated Originate acceptance.
        $stmt = $db->prepare("
            SELECT state, job_id
            FROM dialup_operator_state
            WHERE extension = ?
              AND reservation_token = ?
            FOR UPDATE
        ");
        $stmt->execute([$call['extension'], $token]);
        $operator = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("
            SELECT status
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$call['job_id']]);
        $jobStatus = $stmt->fetchColumn();

        if ($operator &&
            (int)$operator['job_id'] === (int)$call['job_id'] &&
            $operator['state'] === 'calling' &&
            $jobStatus === 'calling') {
            $db->commit();
            return true;
        }

        // Reject inconsistent states before changing any counters.
        if (!$operator ||
            (int)$operator['job_id'] !== (int)$call['job_id'] ||
            $operator['state'] !== 'reserved' ||
            $jobStatus !== 'reserved') {
            throw new RuntimeException(
                'Originate acceptance state conflict'
            );
        }

        $stmt = $db->prepare("
            UPDATE dialup_operator_state
            SET state = 'calling',
                updated_at = NOW()
            WHERE extension = ?
              AND job_id = ?
              AND reservation_token = ?
              AND state = 'reserved'
        ");
        $stmt->execute([
            $call['extension'],
            $call['job_id'],
            $token
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Operator state update failed');
        }

        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = 'calling',
                attempts_today = attempts_today + 1,
                attempts_total = attempts_total + 1,
                last_attempt_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
              AND status = 'reserved'
        ");
        $stmt->execute([$call['job_id']]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Job state update failed');
        }


        $db->commit();
        return true;

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function dialupPrepareOriginate(
    PDO $db,
    int $callId,
    string $token
): string {
    if ($callId <= 0 || !preg_match('/^[a-f0-9]{32}$/D', $token)) {
        throw new InvalidArgumentException('Invalid call ID or token');
    }

    $actionId = 'dialup-call-' . $callId;

    $db->beginTransaction();

    try {
        $stmt = $db->prepare("
            UPDATE dialup_calls
            SET action_id = ?,
                updated_at = NOW()
            WHERE id = ?
              AND reservation_token = ?
              AND status = 'reserved'
              AND action_id IS NULL
        ");

        $stmt->execute([$actionId, $callId, $token]);

        if ($stmt->rowCount() !== 1) {
            $db->rollBack();
            throw new RuntimeException(
                'Call is not eligible for Originate preparation'
            );
        }

        $db->commit();

        return $actionId;

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}

function dialupMarkOriginateDispatch(
    PDO $db,
    int $callId,
    string $token
): bool {
    $stmt = $db->prepare("
        UPDATE dialup_calls
        SET status = 'originating',
            started_at = NOW(),
            updated_at = NOW()
        WHERE id = ?
          AND reservation_token = ?
          AND action_id = ?
          AND status = 'reserved'
    ");

    $stmt->execute([
        $callId,
        $token,
        'dialup-call-' . $callId
    ]);

    return $stmt->rowCount() === 1;
}

function dialupFinishCall(
    PDO $db,
    int $callId,
    string $token,
    string $result,
    bool $externalTransaction = false
): bool {
    $allowedResults = [
        'completed',
        'no_answer',
        'busy',
        'failed',
        'agent_no_answer'
    ];

    if ($callId <= 0 ||
        !preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !in_array($result, $allowedResults, true)) {
        throw new InvalidArgumentException('Invalid call completion parameters');
    }

    if ($externalTransaction) {
        if (!$db->inTransaction()) {
            throw new RuntimeException('External transaction required');
        }
    } else {
        $db->beginTransaction();
    }

    try {
        $stmt = $db->prepare("
            SELECT
                c.job_id,
                c.queue_id,
                c.extension,
                c.status,
                gs.wrapup_seconds
            FROM dialup_calls c
            JOIN dialup_group_settings gs
                ON gs.group_id = c.queue_id
            WHERE c.id = ?
              AND c.reservation_token = ?
            FOR UPDATE
        ");

        $stmt->execute([$callId, $token]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$call ||
            !in_array($call['status'], [
                'originating',
                'ringing',
                'client_answered',
                'agent_connected'
            ], true)) {
            if (!$externalTransaction) {
                $db->rollBack();
            }
            return false;
        }

        $stmt = $db->prepare("
            UPDATE dialup_operator_state
            SET state = 'wrapup',
                wrapup_until = DATE_ADD(
                    NOW(),
                    INTERVAL ? SECOND
                ),
                updated_at = NOW()
            WHERE extension = ?
              AND job_id = ?
              AND reservation_token = ?
              AND state = 'calling'
        ");

        $stmt->execute([
            (int)$call['wrapup_seconds'],
            $call['extension'],
            $call['job_id'],
            $token
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Operator wrapup update failed');
        }

        $jobStatus = $result === 'completed'
            ? 'completed'
            : 'pending';

        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = ?,
                updated_at = NOW()
            WHERE id = ?
              AND status = 'calling'
        ");

        $stmt->execute([$jobStatus, $call['job_id']]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Job completion update failed');
        }

        $callStatus = $result === 'completed'
            ? 'ended'
            : 'failed';

        $stmt = $db->prepare("
            UPDATE dialup_calls
            SET status = ?,
                result = ?,
                ended_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
              AND reservation_token = ?
        ");

        $stmt->execute([
            $callStatus,
            $result,
            $callId,
            $token
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Call completion update failed');
        }

        // Release the GSM reservation in the SAME transaction.
        // Legacy calls without a GSM reservation remain supported.
        $gsmStmt = $db->prepare("
            UPDATE dialup_channel_reservations
            SET state = 'released',
                released_at = NOW(),
                updated_at = NOW()
            WHERE call_id = ?
              AND queue_id = ?
              AND state IN ('reserved', 'active')
        ");

        $gsmStmt->execute([
            $callId,
            (int)$call['queue_id']
        ]);

        if ($gsmStmt->rowCount() > 1) {
            throw new RuntimeException('Unexpected GSM reservation count');
        }

        if (!$externalTransaction) {
            $db->commit();
        }
        return true;

    } catch (Throwable $e) {
        if (!$externalTransaction && $db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}

function dialupReleaseExpiredWrapup(PDO $db): int
{
    $stmt = $db->prepare("
        DELETE FROM dialup_operator_state
        WHERE state = 'wrapup'
          AND wrapup_until IS NOT NULL
          AND wrapup_until <= NOW()
    ");

    $stmt->execute();

    return $stmt->rowCount();
}
