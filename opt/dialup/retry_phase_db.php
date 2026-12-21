<?php

require_once '/opt/dialup/retry_phase.php';

// Read-only queue phase assessment.
// No reservation, Originate or database writes.

function dialupGetQueueRetryPhase(PDO $db, int $queueId): array
{
    if ($queueId <= 0) {
        throw new InvalidArgumentException('Invalid queue ID');
    }

    $stmt = $db->prepare("
        SELECT retry_at_end
        FROM dialup_group_settings
        WHERE group_id = ?
    ");
    $stmt->execute([$queueId]);

    $setting = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$setting) {
        return ['phase' => 'QUEUE_NOT_CONFIGURED'];
    }

    $stmt = $db->prepare("
        SELECT
            SUM(
                status = 'pending'
                AND attempts_today = 0
                AND (
                    next_attempt_at IS NULL
                    OR next_attempt_at <= NOW()
                )
            ) AS new_due,
            SUM(
                status IN ('reserved', 'calling')
                AND (
                    SELECT COUNT(*)
                    FROM dialup_calls c
                    WHERE c.job_id = dialup_jobs.id
                ) = 1
            ) AS active_new,
            SUM(
                status = 'pending'
                AND attempts_today > 0
            ) AS retry_pending,
            SUM(
                status IN ('reserved', 'calling')
            ) AS active_total
        FROM dialup_jobs
        WHERE group_id = ?
          AND list_date = CURDATE()
    ");
    $stmt->execute([$queueId]);

    $stats = $stmt->fetch(PDO::FETCH_ASSOC);

    $newDue = (int)($stats['new_due'] ?? 0);
    $activeNew = (int)($stats['active_new'] ?? 0);

    $phase = dialupRetryPhase(
        (int)$setting['retry_at_end'],
        $newDue,
        $activeNew
    );

    return [
        'queue_id' => $queueId,
        'retry_at_end' => (int)$setting['retry_at_end'],
        'phase' => $phase,
        'new_due' => $newDue,
        'active_new' => $activeNew,
        'retry_pending' => (int)($stats['retry_pending'] ?? 0),
        'active_total' => (int)($stats['active_total'] ?? 0)
    ];
}
