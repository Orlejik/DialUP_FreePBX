<?php
// STEP 268.50.1124
// Uses session-local TEMPORARY tables only.
// No FTP connection, no production database writes.

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/transactional_import_v02.php';

function assert1124(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException('FAILED_' . $label);
    }

    echo "PASS: $label\n";
}

function commit1124(
    PDO $db,
    string $sourceKey,
    string $date,
    array $rows,
    bool $delete
): string {
    return dialupV03CommitCsvV02(
        $db,
        115,
        $sourceKey,
        $date,
        hash('sha256', $sourceKey),
        $rows,
        'isolated-source-A',
        360,
        $delete
    );
}

function expectBlocked1124(
    PDO $db,
    string $sourceKey,
    string $date,
    array $rows,
    bool $delete,
    string $label
): void {
    $blocked = false;

    try {
        commit1124($db, $sourceKey, $date, $rows, $delete);
    } catch (RuntimeException $e) {
        $blocked =
            $e->getMessage() === 'QUEUE_CONFIGURATION_CHANGED';
    }

    assert1124($blocked, $label);
    assert1124(!$db->inTransaction(), $label . '_ROLLBACK');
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

    $tables = [
        'dialup_managed_queues' =>
            'queue_id INT PRIMARY KEY,
             is_managed TINYINT NOT NULL',
        'dialup_group_settings' =>
            'group_id INT PRIMARY KEY',
        'dialup_queue_sources' =>
            'queue_id INT PRIMARY KEY,
             enabled TINYINT NOT NULL,
             uri_ciphertext TEXT NOT NULL,
             update_period_seconds INT NOT NULL,
             delete_after_import TINYINT NOT NULL',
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
             created_at DATETIME,
             updated_at DATETIME',
        'dialup_import_files_v02' =>
            'source_file VARCHAR(190) PRIMARY KEY,
             checksum CHAR(64) NOT NULL,
             group_id INT NOT NULL,
             list_date DATE NOT NULL,
             row_count INT NOT NULL,
             imported_at DATETIME NOT NULL'
    ];

    foreach ($tables as $name => $definition) {
        $db->exec(
            "CREATE TEMPORARY TABLE `$name` " .
            "($definition) ENGINE=InnoDB"
        );
    }

    echo "PASS: FIVE_SESSION_LOCAL_TABLES\n";

    $db->exec(
        'INSERT INTO dialup_managed_queues VALUES (115,1)'
    );

    $db->exec(
        'INSERT INTO dialup_group_settings VALUES (115)'
    );

    $db->exec(
        "INSERT INTO dialup_queue_sources VALUES
         (115,1,'isolated-source-A',360,0)"
    );

    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y-m-d');

    $prefix = 'DU_GR_115/' .
        str_replace('-', '.', $date) . '_';

    $fileNo = $prefix . '999000112401.csv';
    $fileYes = $prefix . '999000112402.csv';
    $fileBlocked = $prefix . '999000112403.csv';

    $rows = [
        [
            'record' => 1,
            'event' => '123456',
            'phone' => '079305150'
        ],
        [
            'record' => 2,
            'event' => '123457',
            'phone' => '079305151'
        ]
    ];

    echo "\n=== TEST A: DELETE NO ===\n";

    assert1124(
        commit1124($db, $fileNo, $date, $rows, false)
            === 'IMPORTED',
        'DELETE_NO_IMPORT'
    );

    assert1124(
        commit1124($db, $fileNo, $date, $rows, false)
            === 'ALREADY_IMPORTED',
        'DELETE_NO_DUPLICATE'
    );

    echo "\n=== TEST B: DELETE YES ===\n";

    $db->exec(
        'UPDATE dialup_queue_sources
         SET delete_after_import=1 WHERE queue_id=115'
    );

    assert1124(
        commit1124($db, $fileYes, $date, $rows, true)
            === 'IMPORTED',
        'DELETE_YES_IMPORT'
    );

    assert1124(
        commit1124($db, $fileYes, $date, $rows, true)
            === 'ALREADY_IMPORTED',
        'DELETE_YES_DUPLICATE'
    );

    echo "\n=== TEST C: CONFIGURATION MISMATCH ===\n";

    expectBlocked1124(
        $db,
        $fileBlocked,
        $date,
        $rows,
        false,
        'DELETE_SETTING_MISMATCH_BLOCKED'
    );

    echo "\n=== TEST D: SOURCE CHANGE ===\n";

    $db->exec(
        "UPDATE dialup_queue_sources
         SET uri_ciphertext='isolated-source-B'
         WHERE queue_id=115"
    );

    expectBlocked1124(
        $db,
        $fileBlocked,
        $date,
        $rows,
        true,
        'SOURCE_CHANGE_BLOCKED'
    );

    echo "\n=== TEST E: FINAL DATABASE INTEGRITY ===\n";

    assert1124(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_jobs'
        )->fetchColumn() === 4,
        'EXACTLY_FOUR_JOBS'
    );

    assert1124(
        (int)$db->query(
            'SELECT COUNT(*) FROM dialup_import_files_v02'
        )->fetchColumn() === 2,
        'EXACTLY_TWO_MANIFESTS'
    );

    assert1124(
        (int)$db->query(
            "SELECT COUNT(*)
             FROM dialup_jobs
             WHERE status='pending'"
        )->fetchColumn() === 4,
        'ALL_JOBS_PENDING'
    );

    assert1124(
        !$db->inTransaction(),
        'NO_OPEN_TRANSACTION'
    );

    echo "\n=== TEST SUMMARY ===\n";
    echo "DELETE_NO: PASS\n";
    echo "DELETE_YES: PASS\n";
    echo "DUPLICATE_PROTECTION: PASS\n";
    echo "CONFIGURATION_ROLLBACK: PASS\n";
    echo "TEMPORARY_TABLES: 5\n";
    echo "PRODUCTION_DATABASE_WRITES: NONE\n";
    echo "FTP_OPERATIONS: NONE\n";
    echo "RESULT: PASS\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        "TEST_FAILED: " .
        ($e instanceof RuntimeException
            ? $e->getMessage()
            : get_class($e)) .
        "\n"
    );
    exit(1);
}
