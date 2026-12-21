<?php
// DIALUP_V03_ISOLATED_TRANSACTION_TEST
// All test tables are TEMPORARY and session-local.
// No FTP connections or production table writes.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once __DIR__ . '/transactional_import_v01.php';

function assertTest(bool $condition, string $name): void
{
    if (!$condition) {
        throw new RuntimeException('TEST_FAILED_' . $name);
    }

    echo "PASS: " . $name . PHP_EOL;
}

function expectFailure(callable $callback, string $name): void
{
    try {
        $callback();
    } catch (RuntimeException $e) {
        echo "PASS: " . $name . PHP_EOL;
        return;
    }

    throw new RuntimeException('EXPECTED_FAILURE_' . $name);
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

    $db->exec('SET SESSION innodb_lock_wait_timeout = 3');

    echo "=== CREATE SESSION-LOCAL TEMPORARY TABLES ===\n";

    $tables = [
        'dialup_managed_queues' => "
            queue_id INT PRIMARY KEY,
            is_managed TINYINT NOT NULL
        ",
        'dialup_group_settings' => "
            group_id INT PRIMARY KEY
        ",
        'dialup_queue_sources' => "
            queue_id INT PRIMARY KEY,
            enabled TINYINT NOT NULL
        ",
        'dialup_jobs' => "
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            source_file VARCHAR(190) NOT NULL UNIQUE,
            group_id INT NOT NULL,
            event_id VARCHAR(64) NOT NULL,
            phone VARCHAR(32) NOT NULL,
            list_date DATE NOT NULL,
            status VARCHAR(32) NOT NULL,
            attempts_today INT NOT NULL,
            attempts_total INT NOT NULL,
            created_at DATETIME,
            updated_at DATETIME
        ",
        'dialup_import_files_v02' => "
            source_file VARCHAR(190) PRIMARY KEY,
            checksum CHAR(64) NOT NULL,
            group_id INT NOT NULL,
            list_date DATE NOT NULL,
            row_count INT NOT NULL,
            imported_at DATETIME NOT NULL
        "
    ];

    foreach ($tables as $name => $definition) {
        $db->exec(
            "CREATE TEMPORARY TABLE `$name` ($definition) ENGINE=InnoDB"
        );
    }

    echo "PASS: FIVE TEMPORARY TABLES CREATED\n";

    // From this point, unqualified table names resolve
    // to the temporary tables in THIS connection only.

    $db->exec("
        INSERT INTO dialup_managed_queues
        (queue_id, is_managed) VALUES (115, 1)
    ");

    $db->exec("
        INSERT INTO dialup_group_settings
        (group_id) VALUES (115)
    ");

    $db->exec("
        INSERT INTO dialup_queue_sources
        (queue_id, enabled) VALUES (115, 1)
    ");

    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y-m-d');

    $fileDate = str_replace('-', '.', $date);
    $source = 'DU_GR_115/' .
        $fileDate . '_999000111222333.csv';

    $rows = [
        [
            'record' => 1,
            'event' => '100001',
            'phone' => '079305150'
        ],
        [
            'record' => 2,
            'event' => '100002',
            'phone' => '079305151'
        ]
    ];

    $checksum = hash(
        'sha256',
        'isolated-test-original-file'
    );

    echo
        "=== TEST 1: SUCCESSFUL IMPORT ===\n";

    $result = dialupV03CommitCsv(
        $db, 115, $source, $date, $checksum, $rows
    );

    assertTest($result === 'IMPORTED', 'IMPORT_RESULT');

    $jobCount = (int)$db->query(
        'SELECT COUNT(*) FROM dialup_jobs'
    )->fetchColumn();

    $manifestCount = (int)$db->query(
        'SELECT COUNT(*) FROM dialup_import_files_v02'
    )->fetchColumn();

    assertTest($jobCount === 2, 'TWO_JOBS_CREATED');
    assertTest($manifestCount === 1, 'MANIFEST_CREATED');

    echo
        "=== TEST 2: DUPLICATE IMPORT ===\n";

    $result = dialupV03CommitCsv(
        $db, 115, $source, $date, $checksum, $rows
    );

    assertTest(
        $result === 'ALREADY_IMPORTED',
        'DUPLICATE_REJECTED'
    );

    assertTest(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 2,
        'NO_DUPLICATE_JOBS'
    );

    echo
        "=== TEST 3: MODIFIED FILE ===\n";

    expectFailure(
        function () use (
            $db, $source, $date, $rows
        ) {
            dialupV03CommitCsv(
                $db,
                115,
                $source,
                $date,
                hash('sha256', 'modified-content'),
                $rows
            );
        },
        'MODIFIED_FILE_BLOCKED'
    );

    echo
        "=== TEST 4: PARTIAL FAILURE ROLLBACK ===\n";

    $badSource = 'DU_GR_115/' .
        $fileDate . '_999000111222334.csv';

    $badRows = [
        [
            'record' => 1,
            'event' => '100003',
            'phone' => '079305152'
        ],
        [
            'record' => 2,
            'event' => 'INVALID_EVENT',
            'phone' => '079305153'
        ]
    ];

    expectFailure(
        function () use (
            $db, $badSource, $date, $badRows
        ) {
            dialupV03CommitCsv(
                $db,
                115,
                $badSource,
                $date,
                hash('sha256', 'bad-file'),
                $badRows
            );
        },
        'INVALID_ROW_CAUSES_ROLLBACK'
    );

    assertTest(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 2,
        'NO_PARTIAL_JOBS'
    );

    assertTest(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_import_files_v02'
        )->fetchColumn() === 1,
        'NO_PARTIAL_MANIFEST'
    );

    echo
        "=== TEST 5: DISABLED QUEUE ===\n";

    $db->exec(
        'UPDATE dialup_queue_sources SET enabled = 0 WHERE queue_id = 115'
    );

    $disabledSource = 'DU_GR_115/' .
        $fileDate . '_999000111222335.csv';

    expectFailure(
        function () use (
            $db, $disabledSource, $date, $rows
        ) {
            dialupV03CommitCsv(
                $db,
                115,
                $disabledSource,
                $date,
                hash('sha256', 'disabled-source'),
                $rows
            );
        },
        'DISABLED_QUEUE_BLOCKED'
    );

    assertTest(
        !$db->inTransaction(),
        'NO_OPEN_TRANSACTION'
    );

    assertTest(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 2,
        'FINAL_TEST_JOB_COUNT'
    );

    echo
        "=== ISOLATION ===\n";

    echo "TEMPORARY_TABLES: 5\n";
    echo "PRODUCTION_TABLE_WRITES: NONE\n";
    echo "FTP_OPERATIONS: NONE\n";
    echo "TEST_RESULT: PASS\n";

} catch (Throwable $e) {
    // No credentials or SQL connection details in output.
    fwrite(STDERR, "TEST_FAILED: " . get_class($e) . "\n");
    exit(1);
}
