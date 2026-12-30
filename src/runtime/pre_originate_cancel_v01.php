<?php

// Dial Up Pre-Originate Reservation Cancel V01
// PHP 7.4 / MariaDB 5.5.
//
// Called ONLY before AMI Originate is sent.
// Atomically releases the reserved job and operator.
// Does not change attempt counters.

function dialupCancelBeforeOriginate(
    PDO $db,
    int $callId,
    string $token
): bool {
    if (
        $callId <= 0 ||
        !preg_match('/^[a-f0-9]{32}$/D', $token) ||
        $db->inTransaction()
    ) {
        throw new InvalidArgumentException(
            'Invalid pre-originate cancellation parameters'
        );
    }

    if (
        $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk'
    ) {
        throw new RuntimeException('Unexpected database');
    }

    $db->exec('SET SESSION innodb_lock_wait_timeout = 3');
    $db->beginTransaction();

    try {
        // LOCK 1: Call
        $stmt = $db->prepare("
            SELECT id, job_id, queue_id, extension,
                   reservation_token, status, action_id,
                   started_at, answered_at, connected_at,
                   ended_at, call_id, result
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
            $call['status'] !== 'reserved' ||
            $call['action_id'] !== "dialup-call-{$callId}" ||
            $call['started_at'] !== null ||
            $call['answered_at'] !== null ||
            $call['connected_at'] !== null ||
            $call['ended_at'] !== null ||
            $call['call_id'] !== null ||
            $call['result'] !== null
        ) {
            $db->rollBack();
            return false;
        }

        // LOCK 2: Pending completion
        $stmt = $db->prepare("
            SELECT call_id
            FROM dialup_pending_completions
            WHERE call_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$callId]);

        if ($stmt->fetchColumn() !== false) {
            $db->rollBack();
            return false;
        }

        // LOCK 3: Operator
        $stmt = $db->prepare("
            SELECT extension, state, job_id, queue_id,
                   reservation_token
            FROM dialup_operator_state
            WHERE extension = ?
            FOR UPDATE
        ");

        $stmt->execute([$call['extension']]);
        $operator = $stmt->fetch(PDO::FETCH_ASSOC);

        // LOCK 4: Job
        $stmt = $db->prepare("
            SELECT id, status, group_id
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");

        $stmt->execute([$call['job_id']]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$operator ||
            $operator['state'] !== 'reserved' ||
            (string)$operator['job_id'] !==
                (string)$call['job_id'] ||
            (string)$operator['queue_id'] !==
                (string)$call['queue_id'] ||
            !hash_equals(
                $token,
                (string)$operator['reservation_token']
            ) ||
            !$job ||
            $job['status'] !== 'reserved' ||
            (string)$job['group_id'] !==
                (string)$call['queue_id']
        ) {
            $db->rollBack();
            return false;
        }

        // Mark the call terminal before releasing resources.
        $stmt = $db->prepare("
            UPDATE dialup_calls
            SET status = 'failed',
                result = 'operator_unavailable_pre_originate',
                ended_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
              AND reservation_token = ?
              AND status = 'reserved'
              AND action_id = ?
              AND started_at IS NULL
        ");

        $stmt->execute([
            $callId,
            $token,
            "dialup-call-{$callId}"
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Call cancellation conflict');
        }

        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = 'pending',
                updated_at = NOW()
            WHERE id = ?
              AND group_id = ?
              AND status = 'reserved'
        ");

        $stmt->execute([
            $call['job_id'],
            $call['queue_id']
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Job release conflict');
        }

        $stmt = $db->prepare("
            DELETE FROM dialup_operator_state
            WHERE extension = ?
              AND job_id = ?
              AND queue_id = ?
              AND reservation_token = ?
              AND state = 'reserved'
        ");

        $stmt->execute([
            $call['extension'],
            $call['job_id'],
            $call['queue_id'],
            $token
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Operator release conflict'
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
