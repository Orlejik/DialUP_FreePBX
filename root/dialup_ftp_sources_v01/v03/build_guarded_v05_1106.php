<?php
// DIALUP_V03_PIPELINE_INTEGRATION_BUILDER_1106
// PHP 7.4. Staging only.

$base = '/root/dialup_ftp_sources_v01/v03';

$pipeline = file_get_contents(
    $base . '/ftp_csv_pipeline_v03.php'
);

$driver = file_get_contents(
    '/opt/dialup/importer_v03_guarded_v04.php'
);

if (!is_string($pipeline) || !is_string($driver)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replaceExactly1106(
    string &$text,
    string $old,
    string $new
): void {
    $count = substr_count($text, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'UNEXPECTED_STRUCTURE_COUNT_' . $count
        );
    }

    $text = str_replace($old, $new, $text);
}

replaceExactly1106(
    $pipeline,
    "require_once __DIR__ . '/ftp_csv_pipeline_v01.php';",
    "require_once __DIR__ . '/ftp_csv_pipeline_base_v02.php';"
);

replaceExactly1106(
    $pipeline,
    'function dialupV03ProcessFtpCsvV03(',
    'function dialupV03ProcessFtpCsvV04('
);

// Replace only the three existing base-pipeline calls.
// All calls must pass the same queue configuration snapshot.

$pattern = '~dialupV03ProcessFtpCsv\(\s*' .
    '\$db,\s*\$conn,\s*\$queueId,\s*' .
    '\$directory,\s*\$filename,\s*' .
    '(true|false),\s*false\s*\)~';

$modes = [];

$pipeline = preg_replace_callback(
    $pattern,
    function (array $match) use (&$modes): string {
        $modes[] = $match[1];

        return "dialupV03ProcessFtpCsvBaseV02(\n" .
            "            \$db,\n" .
            "            \$conn,\n" .
            "            \$queueId,\n" .
            "            \$directory,\n" .
            "            \$filename,\n" .
            "            " . $match[1] . ",\n" .
            "            false,\n" .
            "            \$expectedCiphertext,\n" .
            "            \$expectedPeriod\n" .
            "        )";
    },
    $pipeline,
    -1,
    $count
);

if (!is_string($pipeline) ||
    $count !== 3 ||
    $modes !== ['false', 'true', 'true']) {
    throw new RuntimeException('BASE_CALL_MAPPING_INVALID');
}

if (strpos($pipeline, 'dialupV03ProcessFtpCsv(') !== false ||
    strpos($pipeline, "ftp_csv_pipeline_v01.php") !== false) {
    throw new RuntimeException('OLD_BASE_PATH_REMAINS');
}

replaceExactly1106(
    $driver,
    "require_once __DIR__ . '/ftp_csv_pipeline_v03.php';",
    "require_once __DIR__ . '/ftp_csv_pipeline_v04.php';"
);

replaceExactly1106(
    $driver,
    'dialupV03ProcessFtpCsvV03(',
    'dialupV03ProcessFtpCsvV04('
);

replaceExactly1106(
    $driver,
    'echo "FTP_DELETE_SUPPORTED=NO\n";',
    'echo "FTP_DELETE_SUPPORTED=CONFIGURABLE\n";'
);

if (file_put_contents(
    $base . '/ftp_csv_pipeline_v04.php',
    $pipeline
) === false) {
    throw new RuntimeException('PIPELINE_WRITE_FAILED');
}

if (file_put_contents(
    $base . '/importer_v03_guarded_v05.php',
    $driver
) === false) {
    throw new RuntimeException('DRIVER_WRITE_FAILED');
}

echo "PASS: THREE_BASE_CALLS_GUARDED\n";
echo "PASS: QUEUE_CONFIG_SNAPSHOT_FORWARDED\n";
echo "PASS: GUARDED_DRIVER_V05_BUILT\n";
