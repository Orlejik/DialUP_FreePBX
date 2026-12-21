<?php

require_once '/opt/dialup/pending_apply_v02_gsm_work.php';

function dialupRecoverPendingCompletions(PDO $db): array
{
    $stmt = $db->query("
        SELECT pc.call_id
        FROM dialup_pending_completions pc
        INNER JOIN dialup_calls c ON c.id = pc.call_id
        INNER JOIN dialup_jobs j ON j.id = c.job_id
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = c.queue_id
        WHERE pc.applied_at IS NULL
          AND j.group_id = c.queue_id
          AND mq.is_managed = 1
        ORDER BY pc.call_id
        LIMIT 100
    ");

    $results = [];

    while (($callId = $stmt->fetchColumn()) !== false) {
        $callId = (int)$callId;

        try {
            $results[] = [
                'call_id' => $callId,
                'apply' => dialupApplyPendingCompletion($db, $callId)
            ];
        } catch (Throwable $e) {
            $results[] = [
                'call_id' => $callId,
                'error' => $e->getMessage()
            ];
        }
    }

    return $results;
}
