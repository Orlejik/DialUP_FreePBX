<?php
// DIALUP_V03_CONFIGURATION_GUARD_BUILDER

function replaceOnce(string &$code, string $old, string $new): void
{
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'UNEXPECTED_SOURCE_STRUCTURE_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

$base = '/root/dialup_ftp_sources_v01/v03';

$pipeline = file_get_contents(
    $base . '/ftp_csv_pipeline_v02.php'
);

$driver = file_get_contents(
    '/opt/dialup/importer_v03_guarded_v02.php'
);

if (!is_string($pipeline) || !is_string($driver)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

$guard = <<<'CODE'

// Re-read the current queue settings before protected actions.
// Does not modify the database.
function dialupV03QueueSnapshotValid(
    PDO $db,
    int $queueId,
    string $expectedCiphertext,
    int $expectedPeriod,
    bool $expectedDelete
): bool {
    $stmt = $db->prepare("
        SELECT s.enabled, s.uri_ciphertext,
               s.update_period_seconds,
               s.delete_after_import,
               mq.is_managed
        FROM dialup_queue_sources s
        JOIN dialup_managed_queues mq
          ON mq.queue_id = s.queue_id
        JOIN dialup_group_settings gs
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
        && (int)$row['update_period_seconds'] === $expectedPeriod
        && (int)$row['delete_after_import'] ===
            ($expectedDelete ? 1 : 0);
}
CODE;

replaceOnce(
    $pipeline,
    "require_once __DIR__ . '/ftp_quarantine_delete_v01.php';",
    "require_once __DIR__ . '/ftp_quarantine_delete_v01.php';\n" .
    $guard
);

replaceOnce(
    $pipeline,
    <<<'OLD'
    bool $commitAllowed,
    bool $deleteAfterImport
): string {
OLD,
    <<<'NEW'
    bool $commitAllowed,
    bool $deleteAfterImport,
    string $expectedCiphertext,
    int $expectedPeriod
): string {
NEW
);

replaceOnce(
    $pipeline,
    <<<'OLD'
    // Preserve original V01 behavior when deletion is OFF.
OLD,
    <<<'NEW'
    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        $deleteAfterImport
    )) {
        return 'SOURCE_CONFIGURATION_CHANGED';
    }

    // Preserve original V01 behavior when deletion is OFF.
NEW
);

replaceOnce(
    $pipeline,
    <<<'OLD'
    // A successful database COMMIT already happened.
OLD,
    <<<'NEW'
    // A successful database COMMIT already happened.
OLD
);

replaceOnce(
    $pipeline,
    <<<'OLD'
    $sourceKey = $folder . '/' . $filename;

    $manifest = $db->prepare("
OLD,
    <<<'NEW'
    if (!dialupV03QueueSnapshotValid(
        $db,
        $queueId,
        $expectedCiphertext,
        $expectedPeriod,
        $deleteAfterImport
    )) {
        return 'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED';
    }

    $sourceKey = $folder . '/' . $filename;

    $manifest = $db->prepare("
NEW
);

replaceOnce(
    $pipeline,
    <<<'OLD'
        $cleanup = dialupV03QuarantineDelete(
OLD,
    <<<'NEW'
        if (!dialupV03QueueSnapshotValid(
            $db,
            $queueId,
            $expectedCiphertext,
            $expectedPeriod,
            $deleteAfterImport
        )) {
            return 'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED';
        }

        $cleanup = dialupV03QuarantineDelete(
NEW
);

replaceOnce(
    $driver,
    "require_once __DIR__ . '/ftp_csv_pipeline_v02.php';",
    "require_once __DIR__ . '/ftp_csv_pipeline_v03.php';"
);

replaceOnce(
    $driver,
    'dialupV03ProcessFtpCsvV02(',
    'dialupV03ProcessFtpCsvV03('
);

// Rename the function in the new pipeline.
replaceOnce(
    $pipeline,
    'function dialupV03ProcessFtpCsvV02(',
    'function dialupV03ProcessFtpCsvV03('
);

replaceOnce(
    $driver,
    <<<'OLD'
                        $filename,
                        $import,
                        $delete
OLD,
    <<<'NEW'
                        $filename,
                        $import,
                        $delete,
                        (string)$source['uri_ciphertext'],
                        $period
NEW
);

// Only update last_checked_at when settings remain unchanged.
// Prevent an old processing run from overwriting a new schedule.
replaceOnce(
    $driver,
    <<<'OLD'
        WHERE queue_id = ?
          AND enabled = 1
OLD,
    <<<'NEW'
        WHERE queue_id = ?
          AND enabled = 1
          AND uri_ciphertext = ?
          AND update_period_seconds = ?
          AND delete_after_import = ?
NEW
);

replaceOnce(
    $driver,
    <<<'OLD'
                    $checked->execute([$queueId]);
OLD,
    <<<'NEW'
                    if (!dialupV03QueueSnapshotValid(
                        $db,
                        $queueId,
                        (string)$source['uri_ciphertext'],
                        $period,
                        $delete
                    )) {
                        throw new RuntimeException(
                            'SOURCE_CONFIGURATION_CHANGED'
                        );
                    }

                    $checked->execute([
                        $queueId,
                        $source['uri_ciphertext'],
                        $period,
                        $delete ? 1 : 0
                    ]);

                    if ($checked->rowCount() !== 1) {
                        throw new RuntimeException(
                            'SCHEDULE_UPDATE_NOT_APPLIED'
                        );
                    }
NEW
);

if (file_put_contents(
    $base . '/ftp_csv_pipeline_v03.php',
    $pipeline
) === false) {
    throw new RuntimeException('PIPELINE_WRITE_FAILED');
}

if (file_put_contents(
    $base . '/importer_v03_guarded_v03.php',
    $driver
) === false) {
    throw new RuntimeException('DRIVER_WRITE_FAILED');
}

echo "PASS: CONFIGURATION_GUARD_BUILT\n";
