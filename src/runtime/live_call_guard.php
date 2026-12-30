<?php

// Dial Up controlled Live Test guard.
// Read-only. PHP 7.4 compatible.

function dialupIsAllowedLiveCall(
    PDO $db,
    int $callId,
    int $allowedJobId
): bool {
    if ($callId <= 0 || $allowedJobId <= 0) {
        return false;
    }

    $stmt = $db->prepare("
        SELECT
            c.id
        FROM dialup_calls c
        INNER JOIN dialup_jobs j
            ON j.id = c.job_id
        WHERE c.id = ?
          AND c.job_id = ?
          AND c.queue_id = 115
          AND c.extension = '450'
          AND j.group_id = 115
          AND c.reservation_token REGEXP '^[a-f0-9]{32}$'
        LIMIT 1
    ");

    $stmt->execute([$callId, $allowedJobId]);

    return $stmt->fetchColumn() !== false;
}
