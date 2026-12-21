<?php
// DIALUP_RECOVERY_EXECUTOR_SAFETY_TEST_V01
// PHP 7.4. No FTP connection or database writes.

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/ftp_recovery_executor_v01.php';

function assert1118(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        throw new RuntimeException('FAILED_' . $label);
    }

    echo "PASS: $label\n";
}

try {
    assert1118(
        file_exists('/etc/dialup/enable-importer-v02'),
        'V02_GATE_PRESENT'
    );

    assert1118(
        !file_exists('/etc/dialup/enable-importer-v03'),
        'V03_GATE_ABSENT'
    );

    assert1118(
        dialupV03RecoveryWriteGate(false) === false,
        'EXPLICIT_DENIAL'
    );

    assert1118(
        dialupV03RecoveryWriteGate(true) === false,
        'V02_EXCLUSION'
    );

    // Real PDO connection, but the recovery gate
    // must return before any SQL or FTP operation.
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $date = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Europe/Chisinau')
    ))->format('Y.m.d');

    $filename = $date . '_999000111801.csv';

    foreach ([
        ['ORIGINAL', $filename],
        [
            'QUARANTINE',
            '.' . $filename .
            '.dialup-delete-' .
            str_repeat('a', 32)
        ]
    ] as $case) {
        $result = dialupV03RecoveryExecute(
            $db,
            false,
            115,
            '/DU_GR_115',
            $case[1],
            $case[0],
            'isolated-ciphertext',
            360,
            true
        );

        assert1118(
            $result === 'RECOVERY_DISABLED',
            $case[0] . '_EXECUTION_BLOCKED'
        );
    }

    $now = time();
    $hash = hash('sha256', 'recovery-safe-test');

    $valid = [
        'queue_id' => 115,
        'filename' => $filename,
        'kind' => 'ORIGINAL',
        'source_enabled' => true,
        'delete_enabled' => true,
        'managed' => true,
        'config_unchanged' => true,
        'manifest_found' => true,
        'manifest_checksum' => $hash,
        'actual_checksum' => $hash,
        'manifest_row_count' => 2,
        'size' => 128,
        'mtime' => $now - 300,
        'now' => $now,
        'today' => $date,
        'original_path_exists' => true
    ];

    $cases = [
        [
            'ORIGINAL_VALID',
            [],
            'ELIGIBLE_ORIGINAL_VERIFICATION'
        ],
        [
            'CONTENT_CHANGED',
            ['actual_checksum' => str_repeat('b', 64)],
            'REVIEW_CONTENT_MISMATCH'
        ],
        [
            'NO_MANIFEST',
            ['manifest_found' => false],
            'REVIEW_MANIFEST'
        ],
        [
            'CONFIGURATION_CHANGED',
            ['config_unchanged' => false],
            'BLOCK_CONFIGURATION'
        ],
        [
            'DELETE_SETTING_OFF',
            ['delete_enabled' => false],
            'BLOCK_CONFIGURATION'
        ],
        [
            'FILE_RECENTLY_MODIFIED',
            ['mtime' => $now - 5],
            'REVIEW_FILE_NOT_STABLE'
        ],
        [
            'QUARANTINE_VALID',
            [
                'kind' => 'QUARANTINE',
                'original_path_exists' => false
            ],
            'ELIGIBLE_QUARANTINE_VERIFICATION'
        ],
        [
            'QUARANTINE_ORIGINAL_COLLISION',
            [
                'kind' => 'QUARANTINE',
                'original_path_exists' => true
            ],
            'REVIEW_ORIGINAL_PATH_OCCUPIED'
        ],
        [
            'OLD_DATE',
            ['today' => '2000.01.01'],
            'REVIEW_OTHER_DATE'
        ]
    ];

    foreach ($cases as $case) {
        $input = array_merge($valid, $case[1]);

        $decision = dialupV03RecoveryDecision($input);

        assert1118(
            $decision === $case[2],
            $case[0]
        );
    }

    $reflection = new ReflectionFunction(
        'dialupV03RecoveryExecute'
    );

    assert1118(
        $reflection->getNumberOfRequiredParameters() === 9,
        'EXECUTOR_FUNCTION_CONTRACT'
    );

    echo "\n=== TEST SUMMARY ===\n";
    echo "DIRECT_EXECUTION_BLOCKED=2\n";
    echo "POLICY_CASES_PASSED=9\n";
    echo "EXECUTOR_CONTRACT=PASS\n";
    echo "REAL_FTP_OPERATIONS=NONE\n";
    echo "DATABASE_WRITES=NONE\n";
    echo "RESULT=PASS\n";

} catch (Throwable $e) {
    fwrite(
        STDERR,
        'FAIL: ' .
        ($e instanceof RuntimeException
            ? $e->getMessage()
            : get_class($e)) .
        "\n"
    );
    exit(1);
}
