<?php
// Dial Up Post-Originate Atomic Completion V01
// STAGED LIBRARY ONLY.
//
// Not connected to Listener, Scheduler or Cron.
// No CLI execution mode.
//
// Requires:
// - explicit permission
// - separate root-owned activation gate
// - independently verified CDR/CEL
// - fresh AMI snapshot
// - Locked Guard V02
//
// PHP 7.4 / MariaDB compatible.

require_once '/opt/dialup/call_lifecycle.php';
require_once __DIR__ . '/post_originate_pending_writer_v03.php';
require_once '/opt/dialup/post_originate_locked_guard_v02_staged.php';
require_once __DIR__ . '/agent_recovery_locked_guard_v01.php';

function dialupPostOriginateExecutionGateReady(): bool
{
    $gate = '/etc/dialup/enable-post-originate-recovery';

    if (
        PHP_SAPI !== 'cli' ||
        !function_exists('posix_geteuid') ||
        posix_geteuid() !== 0 ||
        !is_file($gate) ||
        is_link($gate) ||
        fileowner($gate) !== 0
    ) {
        return false;
    }

    // No access for group or other users.
    if ((fileperms($gate) & 0077) !== 0) {
        return false;
    }

    return trim((string)file_get_contents($gate)) === 'ENABLED';
}

function dialupApplyPostOriginateAtomic(
    PDO $db,
    int $callId,
    array $initial,
    array $evidence,
    string $amiState,
    float $amiSnapshotStarted,
    bool $explicitWritePermission = false
): array {

    // Check activation BEFORE any transaction or SQL write.
    if (
        !$explicitWritePermission ||
        !dialupPostOriginateExecutionGateReady()
    ) {
        throw new RuntimeException(
            'Post-Originate execution is not authorized'
        );
    }

    if (
        $callId <= 0 ||
        $db->inTransaction()
    ) {
        throw new RuntimeException(
            'Invalid call or existing transaction'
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

    $db->exec(
        'SET SESSION innodb_lock_wait_timeout = 2'
    );

    $db->exec(
        'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'
    );

    $db->beginTransaction();

    try {

        // LOCK 1: Call.
        $stmt = $db->prepare("
            SELECT
                id, job_id, queue_id, extension,
                reservation_token, action_id,
                status, result, started_at,
                answered_at, connected_at,
                ended_at, updated_at,
                TIMESTAMPDIFF(
                    SECOND, updated_at, NOW()
                ) AS age_seconds
            FROM dialup_calls
            WHERE id = ?
            FOR UPDATE
        ");

        $stmt->execute([$callId]);
        $locked = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$locked) {
            throw new RuntimeException(
                'Locked Call not found'
            );
        }

        // LOCK 2: Pending Completion.
        $stmt = $db->prepare("
            SELECT call_id
            FROM dialup_pending_completions
            WHERE call_id = ?
            FOR UPDATE
        ");

        $stmt->execute([$callId]);
        $pending = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // LOCK 3: Operator.
        $stmt = $db->prepare("
            SELECT
                extension, job_id, queue_id,
                state, reservation_token
            FROM dialup_operator_state
            WHERE extension = ?
            FOR UPDATE
        ");

        $stmt->execute([$locked['extension']]);
        $operator = $stmt->fetch(PDO::FETCH_ASSOC);

        // LOCK 4: Job.
        $stmt = $db->prepare("
            SELECT id, status, group_id
            FROM dialup_jobs
            WHERE id = ?
            FOR UPDATE
        ");

        $stmt->execute([$locked['job_id']]);
        $job = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $db->prepare("
            SELECT is_managed
            FROM dialup_managed_queues
            WHERE queue_id = ?
        ");

        $stmt->execute([$locked['queue_id']]);
        $managed = $stmt->fetchColumn();

        $locked['pending_count'] = count($pending);

        $locked['operator_state'] =
            $operator['state'] ?? null;

        $locked['operator_extension'] =
            $operator['extension'] ?? null;

        $locked['operator_job_id'] =
            $operator['job_id'] ?? null;

        $locked['operator_queue_id'] =
            $operator['queue_id'] ?? null;

        $locked['operator_reservation_token'] =
            $operator['reservation_token'] ?? null;

        $locked['job_status'] =
            $job['status'] ?? null;

        $locked['job_group_id'] =
            $job['group_id'] ?? null;

        $locked['is_managed'] = $managed;

        $databaseNow = (string)$db->query(
            'SELECT NOW()'
        )->fetchColumn();

        $snapshotAge = microtime(true) -
            $amiSnapshotStarted;

        // Independent approval based on locked DB records.
        if (
            ($evidence['classification'] ?? '') ===
            'EVIDENCE_AGENT_NO_ANSWER'
        ) {
            $assessment = dialupAssessAgentRecoveryLocked(
                $initial,
                $locked,
                $evidence,
                $amiState,
                $snapshotAge
            );

            if (
                ($assessment['decision'] ?? '') ===
                'LOCKED_RECHECK_PASSED'
            ) {
                if (!dialupAgentRecoveryTerminalTimeReady(
                    (string)($evidence['ended_at'] ?? ''),
                    $databaseNow
                )) {
                    $assessment['decision'] =
                        'REQUIRES_REVIEW';
                    $assessment['reasons'][] =
                        'terminal_time_not_settled';
                } else {
                    $assessment['ended_at'] =
                        $evidence['ended_at'];
                }
            }
        } else {
            $assessment = dialupAssessPostOriginateLockedRecheck(
                $initial,
                $locked,
                $evidence,
                $amiState,
                $databaseNow,
                $snapshotAge
            );
        }

        if (
            ($assessment['decision'] ?? '') !==
            'LOCKED_RECHECK_PASSED'
        ) {
            $db->rollBack();

            return [
                'status' => 'requires_review',
                'reasons' => $assessment['reasons']
            ];
        }

        // Validate the exact result and historical time.
        $intent = dialupValidatePostRecoveryIntent(
            $callId,
            (string)$locked['reservation_token'],
            $assessment,
            (string)$locked['updated_at']
        );

        // Insert Pending Completion in this transaction.
        // The writer must NOT commit independently.
        $record = dialupInsertPostRecoveryPendingLocked(
            $db,
            $intent,
            true
        );

        if (
            ($record['status'] ?? '') !==
            'inserted_in_external_transaction'
        ) {
            throw new RuntimeException(
                'Pending Completion registration failed'
            );
        }

        // Existing production lifecycle.
        // Reuses current operator/job/call transitions.
        $finished = dialupFinishCall(
            $db,
            $callId,
            (string)$locked['reservation_token'],
            (string)$intent['result'],
            true
        );

        if (!$finished) {
            throw new RuntimeException(
                'Call completion rejected'
            );
        }

        // Preserve actual terminal time confirmed by CEL.
        $stmt = $db->prepare("
            UPDATE dialup_calls
            SET ended_at = ?,
                updated_at = NOW()
            WHERE id = ?
              AND reservation_token = ?
              AND status = 'failed'
              AND result = ?
        ");

        $stmt->execute([
            $intent['ended_at'],
            $callId,
            $locked['reservation_token'],
            $intent['result']
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Historical completion time update failed'
            );
        }

        // Mark Pending Completion as applied atomically.
        $stmt = $db->prepare("
            UPDATE dialup_pending_completions
            SET applied_at = NOW(),
                updated_at = NOW()
            WHERE call_id = ?
              AND reservation_token = ?
              AND result = ?
              AND applied_at IS NULL
        ");

        $stmt->execute([
            $callId,
            $locked['reservation_token'],
            $intent['result']
        ]);

        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException(
                'Pending Completion apply marker failed'
            );
        }

        // All writes become visible together.
        $db->commit();

        return [
            'status' => 'applied',
            'call_id' => $callId,
            'result' => $intent['result'],
            'ended_at' => $intent['ended_at']
        ];

    } catch (Throwable $e) {

        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}