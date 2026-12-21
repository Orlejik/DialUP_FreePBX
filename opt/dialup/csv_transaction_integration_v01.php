<?php
// DIALUP_CSV_TRANSACTION_INTEGRATION_V01
// PHP 7.4; temporary MySQL tables only.
// Never connects to FTP or alters production jobs.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/csv_parser_v02_reused.php';
require_once '/opt/dialup/transactional_import_v01.php';

function checkV03(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException('ASSERT_' . $name);
    }
    echo "PASS: $name\n";
}

$tmp = tempnam(sys_get_temp_dir(), 'du_v03_csv_');
if ($tmp === false) {
    exit(1);
}

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    // These TEMPORARY tables shadow production names
    // exclusively within this database connection.
    $tables = [
        'dialup_managed_queues' =>
            'queue_id INT PRIMARY KEY, is_managed TINYINT NOT NULL',
        'dialup_group_settings' =>
            'group_id INT PRIMARY KEY',
        'dialup_queue_sources' =>
            'queue_id INT PRIMARY KEY, enabled TINYINT NOT NULL',
        'dialup_jobs' =>
            'id BIGINT AUTO_INCREMENT PRIMARY KEY,
             source_file VARCHAR(190) NOT NULL UNIQUE,
             group_id INT NOT NULL,
             event_id VARCHAR(64) NOT NULL,
             phone VARCHAR(32) NOT NULL,
             list_date DATE NOT NULL,
             status VARCHAR(32) NOT NULL,
             attempts_today INT NOT NULL,
             attempts_total INT NOT NULL,
             created_at DATETIME NULL,
             updated_at DATETIME NULL',
        'dialup_import_files_v02' =>
            'source_file VARCHAR(190) PRIMARY KEY,
             checksum CHAR(64) NOT NULL,
             group_id INT NOT NULL,
             list_date DATE NOT NULL,
             row_count INT NOT NULL,
             imported_at DATETIME NOT NULL'
    ];

    foreach ($tables as $name => $columns) {
        $db->exec(
            "CREATE TEMPORARY TABLE `$name` ($columns) ENGINE=InnoDB"
        );
    }

    checkV03(true, 'SESSION_LOCAL_TABLES');

    $db->exec(
        'INSERT INTO dialup_managed_queues VALUES (115,1)'
    );
    $db->exec(
        'INSERT INTO dialup_group_settings VALUES (115)'
    );
    $db->exec(
        'INSERT INTO dialup_queue_sources VALUES (115,1)'
    );

    $today = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y-m-d');

    $filename = str_replace('-', '.', $today) .
        '_999000111222336.csv';

    $source = 'DU_GR_115/' . $filename;

    echo "=== TEST 1: PARSE REAL CSV CONTENT ===\n";

    $csv = "event_id;phone\n" .
           "123456;+37379305150\n" .
           "123457;992079305151\n";

    if (file_put_contents($tmp, $csv) !== strlen($csv)) {
        throw new RuntimeException('TEST_CSV_WRITE_FAILED');
    }

    $rows = dialupV02CsvRows($tmp, $source);

    checkV03(count($rows) === 2, 'TWO_ROWS_PARSED');
    checkV03(
        $rows[0]['event'] === '123456' &&
        $rows[0]['phone'] === '079305150',
        'PHONE_NORMALIZATION'
    );
    checkV03(
        $rows[1]['phone'] === '992079305151',
        '992_PHONE_SUPPORTED'
    );

    checkV03(
        $rows[0]['record'] === 2 &&
        $rows[1]['record'] === 3,
        'HEADER_RECORD_NUMBERING'
    );

    echo "=== TEST 2: TRANSACTIONAL IMPORT ===\n";

    $checksum = hash_file('sha256', $tmp);
    checkV03(is_string($checksum), 'CSV_CHECKSUM');

    $result = dialupV03CommitCsv(
        $db, 115, $source, $today, $checksum, $rows
    );

    checkV03($result === 'IMPORTED', 'CSV_IMPORTED');

    $jobs = $db->query(
        'SELECT source_file, event_id, phone
         FROM dialup_jobs ORDER BY source_file'
    )->fetchAll();

    checkV03(count($jobs) === 2, 'TWO_JOBS_COMMITTED');

    checkV03(
        $jobs[0]['source_file'] === $source . '#000002' &&
        $jobs[1]['source_file'] === $source . '#000003',
        'V02_SOURCE_KEY_FORMAT'
    );

    checkV03(
        $jobs[0]['event_id'] === '123456' &&
        $jobs[0]['phone'] === '079305150',
        'IMPORTED_ROW_VALUES'
    );

    echo "=== TEST 3: REIMPORT SAME CSV ===\n";

    $result = dialupV03CommitCsv(
        $db, 115, $source, $today, $checksum, $rows
    );

    checkV03(
        $result === 'ALREADY_IMPORTED',
        'DUPLICATE_DETECTED'
    );

    checkV03(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 2,
        'NO_DUPLICATE_JOBS'
    );

    echo "=== TEST 4: MODIFIED CSV ===\n";

    $changedBlocked = false;

    try {
        dialupV03CommitCsv(
            $db,
            115,
            $source,
            $today,
            hash('sha256', 'different-file-content'),
            $rows
        );
    } catch (RuntimeException $e) {
        $changedBlocked =
            $e->getMessage() === 'IMPORTED_FILE_CHANGED';
    }

    checkV03(
        $changedBlocked,
        'CHANGED_CSV_REJECTED'
    );

    echo "=== TEST 5: INVALID CSV PARSING ===\n";

    $badCsv = "event_id;phone\n" .
              "123458;079305152\n" .
              "INVALID_EVENT;079305153\n";

    file_put_contents($tmp, $badCsv);

    $parseBlocked = false;

    try {
        dialupV02CsvRows(
            $tmp,
            'DU_GR_115/' .
            str_replace('-', '.', $today) .
            '_999000111222337.csv'
        );
    } catch (RuntimeException $e) {
        $parseBlocked = true;
    }

    checkV03($parseBlocked, 'INVALID_CSV_REJECTED');

    checkV03(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 2,
        'NO_PARTIAL_IMPORT'
    );

    checkV03(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_import_files_v02'
        )->fetchColumn() === 1,
        'MANIFEST_CONSISTENCY'
    );

    checkV03(!$db->inTransaction(), 'NO_OPEN_TRANSACTION');

    echo "=== FINAL INTEGRATION RESULT ===\n";
    echo "CSV_PARSER: PASS\n";
    echo "MYSQL_TRANSACTION: PASS\n";
    echo "SOURCE_KEY_COMPATIBILITY: PASS\n";
    echo "DUPLICATE_PROTECTION: PASS\n";
    echo "PRODUCTION_TABLE_WRITES: NONE\n";
    echo "FTP_OPERATIONS: NONE\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        'FAIL: ' .
        (($e instanceof RuntimeException)
            ? $e->getMessage()
            : get_class($e)) .
        "\n"
    );
    exit(1);
} finally {
    @unlink($tmp);
}
