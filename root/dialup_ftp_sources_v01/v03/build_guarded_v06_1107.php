<?php
// DIALUP GUARDED V06 BUILDER - PHP 7.4

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replace1107(
    string &$code,
    string $old,
    string $new
): void {
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'STRUCTURE_MISMATCH_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

// Stop processing the current queue when the
// transaction reports changed queue settings.

$oldCatch = <<<'OLD'
                } catch (Throwable $e) {
                    $queueSuccessful = false;
                    $stats['errors']++;

                    // No credentials or source identifiers in logs.
                    echo "FILE_PROCESSING_ERROR\n";
                }
OLD;

$newCatch = <<<'NEW'
                } catch (Throwable $e) {
                    $queueSuccessful = false;
                    $stats['errors']++;

                    if ($e instanceof RuntimeException &&
                        $e->getMessage() ===
                            'QUEUE_CONFIGURATION_CHANGED') {

                        echo "QUEUE_CONFIG_CHANGED_DURING_TRANSACTION\n";

                        // Stop processing this queue.
                        // Previously committed jobs remain intact.
                        break;
                    }

                    // Do not expose credentials or CSV contents.
                    echo "FILE_PROCESSING_ERROR\n";
                }
NEW;

replace1107($code, $oldCatch, $newCatch);

// A change detected after COMMIT but before cleanup
// must also stop processing remaining CSV files.

$oldCleanup = <<<'OLD'
                    switch ($result) {
OLD;

$newCleanup = <<<'NEW'
                    if ($result ===
                        'IMPORTED_CLEANUP_SOURCE_CONFIG_CHANGED') {

                        $queueSuccessful = false;
                        $stats['files_imported']++;
                        $stats['files_cleanup_failed']++;
                        $stats['errors']++;

                        echo "QUEUE_CONFIG_CHANGED_AFTER_COMMIT\n";

                        // No further files in this queue.
                        break;
                    }

                    switch ($result) {
NEW;

replace1107($code, $oldCleanup, $newCleanup);

// The existing SOURCE_CONFIGURATION_CHANGED
// check remains in place before the switch.

$required = [
    'QUEUE_CONFIG_CHANGED_STOP',
    'QUEUE_CONFIG_CHANGED_DURING_TRANSACTION',
    'QUEUE_CONFIG_CHANGED_AFTER_COMMIT',
    'ftp_csv_pipeline_v04.php',
    'dialupV03ProcessFtpCsvV04(',
    'enable-importer-v02',
    'enable-importer-v03',
    'dialup-importer.lock'
];

foreach ($required as $needle) {
    if (strpos($code, $needle) === false) {
        throw new RuntimeException(
            'REQUIRED_PROTECTION_MISSING'
        );
    }
}

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: TRANSACTION_CHANGE_STOP_ADDED\n";
echo "PASS: POST_COMMIT_CHANGE_STOP_ADDED\n";
