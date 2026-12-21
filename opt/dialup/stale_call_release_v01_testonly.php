<?php
// TEST ONLY: accepts dialup_test_268, rejects production asterisk.
// Dial Up Stale Call Release V01
// Transactional pre-dispatch recovery.
// NOT connected to Scheduler or Listener.
// Requires separately verified AMI channel snapshot.

require_once '/opt/dialup/reconciliation_logic.php';

function dialupReleaseStalePreDispatch(
    PDO $db,
    int $callId,
    array $amiChannels
): array {
    if ($callId <= 0) {
        throw new InvalidArgumentException('Invalid Call ID');
    }

    if ($db->inTransaction()) {
        throw new RuntimeException('Transaction already active');
    }

    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'dialup_test_268') {
        throw new RuntimeException('Unexpected database');
    }

    // AMI snapshot must be supplied by a trusted caller.
    // This module does not connect to AMI independently.
    $db->exec("SET SESSION innodb_lock_wait_timeout = 3");
    $db->beginTransaction();

    try {
        // Lock Call first to prevent concurrent Originate preparation.
        $stmt = $db->prepare("
            SELECT
                id, job_id, queue_id, extension,
                reservation_token, status, action_id,
                started_at, call_id, updated_at,
                TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age_seconds
            FROM dialup_calls
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$call) {
            $db->rollBack();
            return ['status' => 'call_not_found'];
        }

        if (
            $call['status'] !== 'reserved' ||
            $call['action_id'] !== null ||
            $call['started_at'] !== null ||
            $call['call_id'] !== null ||
            (int)$call['age_seconds'] < 180
        ) {
            $db->rollBack();
            return ['status' => 'not_safe_to_release'];
        }

        // Reject if matching Asterisk channels are still present.
        if (
            dialupDetectCallState(
                $callId,
                $call['status'],
                $amiChannels
            ) === 'ACTIVE_CHANNELS_FOUND'
        ) {
            $db->rollBack();
            return ['status' => 'active_channels_found'];
        }

        // Check for any completion event.
        $stmt = $db->prepare("
            SELECT call_id
            FROM dialup_pending_completions
            WHERE call_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$callId]);

        if ($stmt->fetchColumn() !== false) {
            $db->rollBack();
            return ['status' => 'pending_completion_exists'];
        }

        // Lock operator reservation.
        $stmt = $db->prepare("
            SELECT state, job_id, queue_id, reservation_token,
                   reservation_expires_at
            FROM dialup_operator_state
            WHERE extension = ?
            FOR UPDATE
        ");
        $stmt->execute([$call['extension']]);
        $operator = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$operator ||
            $operator['state'] !== 'reserved' ||
            (string)$operator['job_id'] !== (string)$call['job_id'] ||
            (string)$operator['queue_id'] !== (string)$call['queue_id'] ||
            !hash_equals(
                (string)$call['reservation_token'],
                (string)$operator['reservation_token']
            )
        ) {
            $db->rollBack();
            return ['status' => 'operator_state_conflict'];
        }

        // Lock Job.
        $stmt = $db->prepare("
            SELECT status, group_id
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$call['job_id']]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            !$job ||
            $job['status'] !== 'reserved' ||
            (string)$job['group_id'] !== (string)$call['queue_id']
        ) {
            $db->rollBack();
            return ['status' => 'job_state_conflict'];
        }

        // Verify that the reservation timeout has elapsed.
        if (
            $operator['reservation_expires_at'] === null
        ) {
            $db->rollBack();
            return ['status' => 'reservation_expiry_missing'];
        }

        $stmt = $db->prepare("
            SELECT (? <= NOW()) AS expired
        ");
        $stmt->execute([$operator['reservation_expires_at']]);

        if ((int)$stmt->fetchColumn() !== 1) {
            $db->rollBack();
            return ['status' => 'reservation_not_expired'];
        }

        // All checks passed. Change all three records atomically.
        $stmt = $db->prepare("
            UPDATE dialup_calls
            SET status = 'failed',
                result = 'stale_pre_dispatch',
                ended_at = NOW(),
                updated_at = NOW()
            WHERE id = ?
              AND status = 'reserved'
              AND action_id IS NULL
              AND started_at IS NULL
              AND call_id IS NULL
        ");
        $stmt->execute([$callId]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Call update conflict');
        }

        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = 'pending',
                updated_at = NOW()
            WHERE id = ?
              AND group_id = ?
              AND status = 'reserved'
        ");
        $stmt->execute([$call['job_id'], $call['queue_id']]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Job update conflict');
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
            $call['reservation_token']
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Operator release conflict');
        }

        $db->commit();

        return [
            'status' => 'released',
            'call_id' => $callId,
            'job_id' => (int)$call['job_id']
        ];

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
