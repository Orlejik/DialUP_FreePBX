<?php

// Dial Up Pending Completion Apply v0.1
// PHP 7.4 / MariaDB 5.5.
// Production database module. No AMI or Originate.

require_once '/opt/dialup/call_lifecycle_v04_gsm_work.php';

function dialupApplyPendingCompletion(
    PDO $db,
    int $callId
): array {
    if ($callId <= 0) {
        throw new InvalidArgumentException('Invalid call ID');
    }

    if ($db->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk') {
        throw new RuntimeException('Test database required');
    }

    if ($db->inTransaction()) {
        throw new RuntimeException('Transaction already active');
    }

    $db->beginTransaction();

    try {
        $stmt = $db->prepare("
            SELECT id, job_id, extension, reservation_token, status
            FROM dialup_calls
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$call) {
            throw new RuntimeException('Call not found');
        }

        $stmt = $db->prepare("
            SELECT reservation_token, result, applied_at
            FROM dialup_pending_completions
            WHERE call_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId]);
        $pending = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$pending) {
            $db->rollBack();
            return ['status' => 'no_pending_event'];
        }

        if (!hash_equals(
            (string)$call['reservation_token'],
            (string)$pending['reservation_token']
        )) {
            throw new RuntimeException('Reservation token mismatch');
        }

        if ($pending['applied_at'] !== null) {
            $db->commit();
            return ['status' => 'already_applied'];
        }

        $stmt = $db->prepare("
            SELECT state, job_id, reservation_token
            FROM dialup_operator_state
            WHERE extension = ?
            FOR UPDATE
        ");
        $stmt->execute([$call['extension']]);
        $operator = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("
            SELECT status
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$call['job_id']]);
        $jobStatus = $stmt->fetchColumn();

        if ($jobStatus !== 'calling' ||
            !$operator ||
            $operator['state'] !== 'calling' ||
            (string)$operator['job_id'] !==
                (string)$call['job_id'] ||
            $operator['reservation_token'] !==
                $call['reservation_token']) {
            $db->rollBack();
            return ['status' => 'deferred'];
        }

        $finished = dialupFinishCall(
            $db,
            $callId,
            (string)$pending['reservation_token'],
            (string)$pending['result'],
            true
        );

        if (!$finished) {
            throw new RuntimeException('Call completion failed');
        }

        $stmt = $db->prepare("
            UPDATE dialup_pending_completions
            SET applied_at = NOW(),
                updated_at = NOW()
            WHERE call_id = ?
              AND applied_at IS NULL
        ");
        $stmt->execute([$callId]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Pending marker update failed');
        }

        $db->commit();

        return [
            'status' => 'applied',
            'call_id' => $callId,
            'result' => $pending['result']
        ];

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
