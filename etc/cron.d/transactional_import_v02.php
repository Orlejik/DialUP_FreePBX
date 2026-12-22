<?php
// DIALUP_TRANSACTIONAL_IMPORT_V01
// PHP 7.4 compatible.
// Must be called under shared V02/V03 importer lock.
// No FTP operations or remote deletion.

function dialupV03CommitCsvV02(
    PDO $db,
    int $queueId,
    string $sourceKey,
    string $listDate,
    string $checksum,
    array $rows,
    string $expectedCiphertext,
    int $expectedPeriod,
    bool $expectedDelete
): string {

    if ($queueId <= 0 ||
        !preg_match(
            '/^DU_GR_([0-9]{2,10})\/[0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv$/D',
            $sourceKey,
            $matches
        ) ||
        (int)$matches[1] !== $queueId ||
        strlen($sourceKey) > 176 ||
        !preg_match(
            '/^[0-9a-f]{64}$/D',
            $checksum
        ) ||
        !preg_match(
            '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',
            $listDate
        ) ||
        !$rows ||
        count($rows) > 100000) {
        throw new RuntimeException(
            'IMPORT_INPUT_INVALID'
        );
    }

    $expectedDate = substr($sourceKey, strlen('DU_GR_' .
        $queueId . '/'), 10);

    if (str_replace('.', '-', $expectedDate) !== $listDate ||
        $listDate !== (new DateTimeImmutable(
            'now',
            new DateTimeZone('Europe/Chisinau')
        ))->format('Y-m-d')) {
        throw new RuntimeException(
            'IMPORT_DATE_MISMATCH'
        );
    }

    $db->beginTransaction();

    try {
        // Recheck queue state inside the transaction.
        $queue = $db->prepare("
            SELECT mq.queue_id,
                   s.uri_ciphertext,
                   s.update_period_seconds,
                   s.delete_after_import
            FROM dialup_managed_queues mq
            INNER JOIN dialup_group_settings gs
                ON gs.group_id = mq.queue_id
            INNER JOIN dialup_queue_sources s
                ON s.queue_id = mq.queue_id
            WHERE mq.queue_id = ?
              AND mq.is_managed = 1
              AND s.enabled = 1
            FOR UPDATE
        ");

        $queue->execute([$queueId]);

        $queueRow = $queue->fetch(PDO::FETCH_ASSOC);

        if (!$queueRow) {
            throw new RuntimeException(
                'QUEUE_NOT_ENABLED'
            );
        }

        if ($expectedCiphertext === '' ||
            $expectedPeriod < 60 ||
            $expectedPeriod > 86400 ||
            !is_string($queueRow['uri_ciphertext']) ||
            !hash_equals(
                $expectedCiphertext,
                $queueRow['uri_ciphertext']
            ) ||
            (int)$queueRow['update_period_seconds'] !==
                $expectedPeriod ||
            (int)$queueRow['delete_after_import'] !==
                ($expectedDelete ? 1 : 0)) {
            throw new RuntimeException(
                'QUEUE_CONFIGURATION_CHANGED'
            );
        }

        $check = $db->prepare("
            SELECT checksum, row_count, group_id, list_date
            FROM dialup_import_files_v02
            WHERE source_file = ?
            FOR UPDATE
        ");

        $check->execute([$sourceKey]);
        $existing = $check->fetch(PDO::FETCH_ASSOC);

        if ($existing) {
            if ($existing['checksum'] !== $checksum ||
                (int)$existing['row_count'] !== count($rows) ||
                (int)$existing['group_id'] !== $queueId ||
                $existing['list_date'] !== $listDate) {
                throw new RuntimeException(
                    'IMPORTED_FILE_CHANGED'
                );
            }

            $db->rollBack();
            return 'ALREADY_IMPORTED';
        }

        $insert = $db->prepare("
            INSERT INTO dialup_jobs
            (source_file, group_id, event_id, phone,
             list_date, status, attempts_today,
             attempts_total, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 'pending',
                    0, 0, NOW(), NOW())
        ");

        foreach ($rows as $row) {
            $record = $row['record'] ?? null;
            $event = $row['event'] ?? null;
            $phone = $row['phone'] ?? null;

            if (!is_int($record) ||
                $record < 1 ||
                !is_string($event) ||
                !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $event) ||
                !is_string($phone) ||
                !preg_match(
                    '/^(?:0[0-9]{8}|9920[0-9]{8})$/D',
                    $phone
                )) {
                throw new RuntimeException(
                    'INVALID_CSV_ROW'
                );
            }

            $rowKey = $sourceKey . '#' .
                str_pad(
                    (string)$record,
                    6,
                    '0',
                    STR_PAD_LEFT
                );

            if (strlen($rowKey) > 190) {
                throw new RuntimeException(
                    'ROW_KEY_TOO_LONG'
                );
            }

            $insert->execute([
                $rowKey,
                $queueId,
                $event,
                $phone,
                $listDate
            ]);
        }

        $manifest = $db->prepare("
            INSERT INTO dialup_import_files_v02
            (source_file, checksum, group_id,
             list_date, row_count, imported_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");

        $manifest->execute([
            $sourceKey,
            $checksum,
            $queueId,
            $listDate,
            count($rows)
        ]);

        $db->commit();

        return 'IMPORTED';

    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        throw $e;
    }
}
