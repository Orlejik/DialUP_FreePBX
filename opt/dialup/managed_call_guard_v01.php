<?php

// Dial Up managed call guard v0.1.
// Read-only validation. PHP 7.4 / MariaDB 5.5.

function dialupIsManagedCall(PDO $db, int $callId): bool
{
    if ($callId <= 0) {
        return false;
    }

    $stmt = $db->prepare("
        SELECT c.id
        FROM dialup_calls c
        INNER JOIN dialup_jobs j
            ON j.id = c.job_id
        INNER JOIN dialup_operator_state os
            ON os.job_id = c.job_id
           AND os.extension = c.extension
           AND os.reservation_token = c.reservation_token
           AND os.queue_id = c.queue_id
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = c.queue_id
        WHERE c.id = ?
          AND j.group_id = c.queue_id
          AND j.status IN ('reserved', 'calling')
          AND c.status IN (
              'reserved',
              'originating',
              'ringing',
              'client_answered',
              'agent_connected'
          )
          AND os.state IN ('reserved', 'calling')
          AND mq.is_managed = 1
        LIMIT 1
    ");

    $stmt->execute([$callId]);

    return $stmt->fetchColumn() !== false;
}
