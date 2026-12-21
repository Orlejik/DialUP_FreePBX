<?php
// DIALUP GUARDED V02 BUILDER
// Builds new driver without modifying original.

if ($argc !== 3) {
    exit(2);
}

$source = file_get_contents($argv[1]);

if (!is_string($source)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replaceExactlyOnce(
    string &$source,
    string $old,
    string $new
): void {
    $count = substr_count($source, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'UNEXPECTED_SOURCE_STRUCTURE_COUNT_' . $count
        );
    }

    $source = str_replace($old, $new, $source);
}

// Load the new pipeline, keeping old modules unchanged.
replaceExactlyOnce(
    $source,
    "require_once __DIR__ . '/ftp_csv_pipeline_v01.php';",
    "require_once __DIR__ . '/ftp_csv_pipeline_v02.php';"
);

// Use the new pipeline function.
replaceExactlyOnce(
    $source,
    'dialupV03ProcessFtpCsv(',
    'dialupV03ProcessFtpCsvV02('
);

// Add explicit cleanup statistics.
replaceExactlyOnce(
    $source,
    "    'files_imported' => 0,",
    "    'files_imported' => 0,\n" .
    "    'files_deleted' => 0,\n" .
    "    'files_cleanup_failed' => 0,"
);

// Successful import followed by FTP deletion.
replaceExactlyOnce(
    $source,
    <<<'OLD'
                        case 'ALREADY_IMPORTED':
OLD,
    <<<'NEW'
                        case 'IMPORTED_AND_DELETED':
                            $stats['files_imported']++;
                            $stats['files_deleted']++;
                            break;

                        case 'ALREADY_IMPORTED':
NEW
);

// Cleanup failures are explicitly separate from
// database transaction failures.
replaceExactlyOnce(
    $source,
    <<<'OLD'
                        default:
                            $queueSuccessful = false;
                            $stats['errors']++;
                            echo "FILE_STATUS=UNEXPECTED\n";
                            continue 2;
OLD,
    <<<'NEW'
                        default:
                            if (strpos(
                                $result,
                                'IMPORTED_CLEANUP_'
                            ) === 0) {
                                $stats['files_imported']++;
                                $stats['files_cleanup_failed']++;
                                $stats['errors']++;
                                $queueSuccessful = false;

                                echo "FILE_STATUS=IMPORTED_CLEANUP_FAILED\n";
                                break;
                            }

                            $queueSuccessful = false;
                            $stats['errors']++;
                            echo "FILE_STATUS=UNEXPECTED\n";
                            continue 2;
NEW
);

if (strpos($source, 'ftp_delete(') !== false ||
    strpos($source, 'ftp_rename(') !== false) {
    throw new RuntimeException(
        'DIRECT_FTP_MUTATION_NOT_ALLOWED'
    );
}

if (file_put_contents($argv[2], $source) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: GUARDED_V02_DRIVER_BUILT\n";
