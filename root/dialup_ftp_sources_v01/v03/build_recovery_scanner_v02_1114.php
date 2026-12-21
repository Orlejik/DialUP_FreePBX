<?php
// STEP 268.50.1114
// Safe source-to-source transformation, PHP 7.4.

if ($argc !== 3) {
    exit(2);
}

$code = file_get_contents($argv[1]);

if (!is_string($code)) {
    throw new RuntimeException('SOURCE_READ_FAILED');
}

function replace1114(
    string &$code,
    string $old,
    string $new
): void {
    $count = substr_count($code, $old);

    if ($count !== 1) {
        throw new RuntimeException(
            'STRUCTURE_MISMATCH_COUNT_' . $count
        );
    }

    $code = str_replace($old, $new, $code);
}

replace1114(
    $code,
    '// DIALUP_FTP_RECOVERY_RECONCILE_V01',
    '// DIALUP_FTP_RECOVERY_RECONCILE_V02'
);

replace1114(
    $code,
    "require_once '/opt/dialup/queue_source_crypto_v03.php';",
    "require_once '/opt/dialup/queue_source_crypto_v03.php';\n" .
    "require_once '/opt/dialup/ftp_queue_config_guard_v01.php';\n" .
    "require_once '/opt/dialup/ftp_recovery_policy_v01.php';"
);

replace1114(
    $code,
    "SELECT s.queue_id, s.uri_ciphertext,\n" .
    '               s.delete_after_import',
    "SELECT s.queue_id, s.uri_ciphertext,\n" .
    '               s.enabled, s.update_period_seconds,' .
    '               s.delete_after_import'
);

replace1114(
    $code,
    "        'verified_matches' => 0,",
    "        'verified_matches' => 0,\n" .
    "        'policy_eligible' => 0,\n" .
    "        'policy_review' => 0,"
);

$old = <<<'OLD'
                if ($result === 'CONTENT_MATCH') {
                    $stats['verified_matches']++;
                    echo "$kind=COMMITTED_CONTENT_VERIFIED\n";
                } elseif ($result === 'CONTENT_MISMATCH') {
OLD;

$new = <<<'NEW'
                if ($result === 'CONTENT_MATCH') {
                    $stats['verified_matches']++;

                    // A matching checksum is necessary, but
                    // never sufficient for FTP deletion.
                    $snapshotValid = dialupV03QueueSnapshotValid(
                        $db,
                        $qid,
                        $source['uri_ciphertext'],
                        (int)$source['update_period_seconds'],
                        $deleteEnabled
                    );

                    $remote = $dir . '/' . $name;

                    $size = @ftp_size($ftp, $remote);
                    $mtime = @ftp_mdtm($ftp, $remote);

                    $originalPresent = $kind === 'ORIGINAL'
                        ? $size >= 0
                        : @ftp_size(
                            $ftp,
                            $dir . '/' . $original
                        ) >= 0;

                    $today = (new DateTimeImmutable(
                        'now',
                        new DateTimeZone('Europe/Chisinau')
                    ))->format('Y.m.d');

                    $decision = dialupV03RecoveryDecision([
                        'queue_id' => $qid,
                        'filename' => $original,
                        'kind' => $kind,
                        'source_enabled' =>
                            (int)$source['enabled'] === 1,
                        'delete_enabled' => $deleteEnabled,
                        'managed' => true,
                        'config_unchanged' => $snapshotValid,
                        'manifest_found' => true,
                        'manifest_checksum' =>
                            (string)$record['checksum'],
                        'actual_checksum' =>
                            (string)$record['checksum'],
                        'manifest_row_count' =>
                            (int)$record['row_count'],
                        'size' => $size,
                        'mtime' => $mtime,
                        'now' => time(),
                        'today' => $today,
                        'original_path_exists' =>
                            $originalPresent
                    ]);

                    if (strpos($decision, 'ELIGIBLE_') === 0) {
                        $stats['policy_eligible']++;
                    } else {
                        $stats['policy_review']++;
                    }

                    echo "$kind=$decision\n";

                } elseif ($result === 'CONTENT_MISMATCH') {
NEW;

replace1114($code, $old, $new);

if (substr_count(
    $code,
    'dialupV03RecoveryDecision('
) !== 1) {
    throw new RuntimeException(
        'POLICY_CALL_COUNT_INVALID'
    );
}

if (substr_count(
    $code,
    'dialupV03QueueSnapshotValid('
) !== 1) {
    throw new RuntimeException(
        'CONFIG_GUARD_COUNT_INVALID'
    );
}

if (file_put_contents($argv[2], $code) === false) {
    throw new RuntimeException('OUTPUT_WRITE_FAILED');
}

echo "PASS: POLICY_INTEGRATION_BUILT\n";
echo "PASS: CONFIGURATION_GUARD_CONNECTED\n";
echo "PASS: MANIFEST_AND_CONTENT_CHECK_PRESERVED\n";
