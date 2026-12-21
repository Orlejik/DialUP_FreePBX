<?php
require_once '/opt/dialup/retry_eligibility.php';
require_once '/opt/dialup/dispatch_admission_v01.php';
require_once '/opt/dialup/channel_reservation_v03_work.php';
// Dial Up reservation module v0.1
// PHP 7.4 / MariaDB 5.5
// No AMI Originate. No automatic execution.

function dialupReserve(PDO $db, int $jobId, string $extension): array
{
    if ($jobId <= 0 || !preg_match('/^[0-9]{2,20}$/', $extension)) {
        throw new InvalidArgumentException('Invalid job or extension');
    }

    $token = bin2hex(random_bytes(16));

    try {
        $db->beginTransaction();

        // DIALUP_DISPATCH_ADMISSION_V01
        // Lock global admission before Job locking.
        $dispatchSettings = dialupDispatchAcquire($db);

        // Lock the job to prevent concurrent reservation.
        $stmt = $db->prepare("
            SELECT
                id,
                group_id,
                status,
                list_date,
                attempts_today,
                next_attempt_at
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");
        $stmt->execute([$jobId]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$job || $job['status'] !== 'pending') {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'job_not_pending'
            ];
        }

        // Validate previous attempts before creating a reservation.
        $retryCheck = dialupCheckRetryEligibility($db, $jobId);

        if (!$retryCheck['eligible']) {
            $db->rollBack();

            return [
                'success' => false,
                'reason' => 'retry_not_eligible',
                'detail' => $retryCheck['reason']
            ];
        }
        // Only jobs from today's list may be reserved.
        $stmt = $db->query("SELECT CURDATE()");
        $today = $stmt->fetchColumn();

        if ($job['list_date'] !== $today) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'job_date_mismatch'
            ];
        }

        // Do not reserve a job before its next scheduled attempt.
        $stmt = $db->query("SELECT NOW()");
        $dbNow = $stmt->fetchColumn();

        if ($job['next_attempt_at'] !== null &&
            $job['next_attempt_at'] > $dbNow) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'retry_not_due'
            ];
        }

        // Read and lock queue settings for reservation validation.
        $stmt = $db->prepare("
            SELECT
                enabled,
                max_attempts_per_day,
                start_time,
                end_time,
                start_day,
                end_day
            FROM dialup_group_settings
            WHERE group_id = ?
            FOR UPDATE
        ");
        $stmt->execute([$job['group_id']]);
        $queueSettings = $stmt->fetch(PDO::FETCH_ASSOC);
        // Queue must exist and be enabled for Dial Up.
        if (!$queueSettings) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'queue_not_configured'
            ];
        }

        // Revalidate managed-queue membership inside the reservation.
        $managedStmt = $db->prepare("
            SELECT is_managed
            FROM dialup_managed_queues
            WHERE queue_id = ?
        ");
        $managedStmt->execute([(int)$job['group_id']]);

        if ((int)$managedStmt->fetchColumn() !== 1) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'queue_not_managed'
            ];
        }

        if ((int)$queueSettings['enabled'] !== 1) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'queue_disabled'
            ];
        }

        // Enforce the queue's daily attempt limit.
        if ((int)$job['attempts_today'] >=
            (int)$queueSettings['max_attempts_per_day']) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'attempts_limit_reached'
            ];
        }
        // Enforce queue calling schedule using the database clock.
        $stmt = $db->query("
            SELECT
                WEEKDAY(NOW()) + 1 AS weekday,
                CURTIME() AS db_time
        ");
        $dbClock = $stmt->fetch(PDO::FETCH_ASSOC);

        if (
            $queueSettings['start_day'] === null ||
            $queueSettings['end_day'] === null ||
            $queueSettings['start_time'] === null ||
            $queueSettings['end_time'] === null ||
            (int)$dbClock['weekday'] < (int)$queueSettings['start_day'] ||
            (int)$dbClock['weekday'] > (int)$queueSettings['end_day'] ||
            $dbClock['db_time'] < $queueSettings['start_time'] ||
            $dbClock['db_time'] >= $queueSettings['end_time']
        ) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'outside_calling_schedule'
            ];
        }
        // Enforce concurrency limits inside the reservation transaction.
        $dispatchDecision = dialupDispatchCheckLimits(
            $db,
            $dispatchSettings,
            (int)$job['group_id']
        );

        if (!$dispatchDecision['allowed']) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => $dispatchDecision['reason']
            ];
        }
        // Verify that this operator is enabled for the job's queue.
        $stmt = $db->prepare("
            SELECT enabled
            FROM dialup_operator_settings
            WHERE queue_id = ?
              AND extension = ?
            FOR UPDATE
        ");

        $stmt->execute([
            (string)$job['group_id'],
            $extension
        ]);

        $operatorSettings = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$operatorSettings ||
            (int)$operatorSettings['enabled'] !== 1) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'operator_not_enabled'
            ];
        }
        // An operator must not have another active Dial Up state.
        $stmt = $db->prepare("
            SELECT extension
            FROM dialup_operator_state
            WHERE extension = ?
            FOR UPDATE
        ");
        $stmt->execute([$extension]);

        if ($stmt->fetch()) {
            $db->rollBack();
            return [
                'success' => false,
                'reason' => 'operator_reserved'
            ];
        }

        // Create the operator reservation.
        $stmt = $db->prepare("
            INSERT INTO dialup_operator_state (
                extension,
                state,
                job_id,
                queue_id,
                reservation_token,
                reserved_at,
                reservation_expires_at,
                updated_at
            ) VALUES (
                ?,
                'reserved',
                ?,
                ?,
                ?,
                NOW(),
                DATE_ADD(NOW(), INTERVAL 120 SECOND),
                NOW()
            )
        ");

        $stmt->execute([
            $extension,
            $jobId,
            $job['group_id'],
            $token
        ]);

        // Reserve the job in the same transaction.
        $stmt = $db->prepare("
            UPDATE dialup_jobs
            SET status = 'reserved',
                updated_at = NOW()
            WHERE id = ?
              AND status = 'pending'
        ");

        $stmt->execute([$jobId]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException('Job reservation update failed');
        }

        // Register the call attempt in the same transaction.
        $stmt = $db->prepare("
            INSERT INTO dialup_calls (
                job_id,
                queue_id,
                extension,
                reservation_token,
                status,
                created_at,
                updated_at
            ) VALUES (
                ?, ?, ?, ?, 'reserved', NOW(), NOW()
            )
        ");

        $stmt->execute([
            $jobId,
            $job['group_id'],
            $extension,
            $token
        ]);

        $callId = (int)$db->lastInsertId();

        // DIALUP_GSM_DISPATCH_RESERVATION_V05
        // Reserve GSM capacity in the existing DB transaction.
        $channelReservation = dialupReserveChannel(
            $db,
            $callId,
            (int)$job['group_id']
        );

        if (empty($channelReservation['allowed'])) {
            $db->rollBack();

            return [
                'success' => false,
                'reason' => 'gsm_channel_unavailable',
                'detail' => $channelReservation['reason'] ?? 'unknown'
            ];
        }
        $db->commit();

        return [
            'success' => true,
            'job_id' => $jobId,
            'call_id' => $callId,
            'queue_id' => (int)$job['group_id'],
            'extension' => $extension,
            'reservation_token' => $token
        ];

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        if ($e instanceof PDOException) {
            $driverCode = isset($e->errorInfo[1])
                ? (int)$e->errorInfo[1]
                : 0;

            if ($driverCode === 1205 || $driverCode === 1213) {
                return [
                    'success' => false,
                    'reason' => 'db_lock_conflict'
                ];
            }

            if ($driverCode === 1062) {
                return [
                    'success' => false,
                    'reason' => 'reservation_conflict'
                ];
            }
        }

        throw $e;
    }
}
