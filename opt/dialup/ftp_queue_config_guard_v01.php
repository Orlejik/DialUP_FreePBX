<?php
// DIALUP_FTP_QUEUE_CONFIG_GUARD_V01
// Read-only validation of current queue settings.

function dialupV03QueueSnapshotValid(
    PDO $db,
    int $queueId,
    string $expectedCiphertext,
    int $expectedPeriod,
    bool $expectedDelete
): bool {
    $stmt = $db->prepare("
        SELECT
            s.enabled,
            s.uri_ciphertext,
            s.update_period_seconds,
            s.delete_after_import,
            mq.is_managed
        FROM dialup_queue_sources s
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = s.queue_id
        INNER JOIN dialup_group_settings gs
            ON gs.group_id = s.queue_id
        WHERE s.queue_id = ?
        LIMIT 1
    ");

    $stmt->execute([$queueId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row)
        && (int)$row['enabled'] === 1
        && (int)$row['is_managed'] === 1
        && is_string($row['uri_ciphertext'])
        && hash_equals(
            $expectedCiphertext,
            $row['uri_ciphertext']
        )
        && (int)$row['update_period_seconds'] ===
            $expectedPeriod
        && (int)$row['delete_after_import'] ===
            ($expectedDelete ? 1 : 0);
}
