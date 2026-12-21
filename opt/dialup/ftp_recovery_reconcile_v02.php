<?php
// DIALUP_FTP_RECOVERY_RECONCILE_V02
// PHP 7.4. Read-only FTP and MySQL reconciliation.
// Never performs FTP rename/delete or database writes.

if (PHP_SAPI !== 'cli' || $argc !== 2 ||
    $argv[1] !== '--scan') {
    fwrite(STDERR, "Usage: --scan\n");
    exit(2);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';
require_once '/opt/dialup/ftp_queue_config_guard_v01.php';
require_once '/opt/dialup/ftp_recovery_policy_v01.php';

function dialupRecoveryHash(
    $ftp,
    string $remote,
    string $expected
): string {
    $size = @ftp_size($ftp, $remote);
    $mtime = @ftp_mdtm($ftp, $remote);

    if ($size < 1 || $size > 52428800 ||
        $mtime <= 0 || $mtime > time() - 120) {
        return 'FILE_NOT_STABLE';
    }

    $tmp = tempnam(sys_get_temp_dir(), 'du_recovery_');

    if ($tmp === false) {
        return 'TEMP_FILE_ERROR';
    }

    try {
        if (!@ftp_get($ftp, $tmp, $remote, FTP_BINARY)) {
            return 'DOWNLOAD_ERROR';
        }

        clearstatcache(true, $tmp);

        if (filesize($tmp) !== $size ||
            @ftp_size($ftp, $remote) !== $size ||
            @ftp_mdtm($ftp, $remote) !== $mtime) {
            return 'FILE_CHANGED_DURING_READ';
        }

        $actual = hash_file('sha256', $tmp);

        if (!is_string($actual)) {
            return 'HASH_ERROR';
        }

        return hash_equals($expected, $actual)
            ? 'CONTENT_MATCH'
            : 'CONTENT_MISMATCH';

    } finally {
        @unlink($tmp);
    }
}

$lock = @fopen(
    '/var/lib/asterisk/dialup-importer.lock',
    'c'
);

if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "IMPORTER_BUSY\n");
    exit(3);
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

    $sources = $db->query("
        SELECT s.queue_id, s.uri_ciphertext,
               s.enabled, s.update_period_seconds,               s.delete_after_import
        FROM dialup_queue_sources s
        JOIN dialup_managed_queues mq
          ON mq.queue_id = s.queue_id
        JOIN dialup_group_settings gs
          ON gs.group_id = s.queue_id
        WHERE mq.is_managed = 1
          AND s.uri_ciphertext IS NOT NULL
        ORDER BY s.queue_id
    ")->fetchAll();

    $manifest = $db->prepare("
        SELECT checksum, row_count
        FROM dialup_import_files_v02
        WHERE source_file = ?
          AND group_id = ?
        LIMIT 1
    ");

    $stats = [
        'queues_scanned' => 0,
        'candidates' => 0,
        'verified_matches' => 0,
        'policy_eligible' => 0,
        'policy_review' => 0,
        'mismatches' => 0,
        'missing_manifest' => 0,
        'unverified' => 0,
        'errors' => 0
    ];

    foreach ($sources as $source) {
        $qid = (int)$source['queue_id'];
        $deleteEnabled =
            (int)$source['delete_after_import'] === 1;

        $ftp = false;
        echo "QUEUE=$qid\n";

        try {
            $uri = dialupQueueSourceDecrypt(
                $source['uri_ciphertext'],
                $qid,
                '/etc/dialup/queue_source.key'
            );

            $cfg = dialupQueueSourceParseUri($uri);
            unset($uri);

            if ((int)$cfg['folder_queue_id'] !== $qid) {
                throw new RuntimeException('FOLDER_MISMATCH');
            }

            $dir = rtrim($cfg['path'], '/');

            $ftp = @ftp_connect(
                $cfg['host'],
                (int)$cfg['port'],
                10
            );

            if (!$ftp) {
                throw new RuntimeException('CONNECT_FAILED');
            }

            @ftp_set_option($ftp, FTP_TIMEOUT_SEC, 15);

            if (!@ftp_login(
                $ftp,
                $cfg['username'],
                $cfg['password']
            )) {
                throw new RuntimeException('LOGIN_FAILED');
            }

            unset($cfg['password']);

            if (!@ftp_pasv($ftp, true)) {
                throw new RuntimeException('PASSIVE_FAILED');
            }

            $entries = @ftp_nlist($ftp, $dir);

            if ($entries === false) {
                throw new RuntimeException('LIST_FAILED');
            }

            $stats['queues_scanned']++;
            $queueCandidates = 0;

            foreach ($entries as $entry) {
                $name = basename(rtrim((string)$entry, '/'));
                $original = null;
                $kind = null;

                if (preg_match(
                    '/^\.([0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv)' .
                    '\.dialup-delete-[a-f0-9]{32}$/D',
                    $name,
                    $m
                )) {
                    $original = $m[1];
                    $kind = 'QUARANTINE';
                } elseif ($deleteEnabled && preg_match(
                    '/^[0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv$/D',
                    $name
                )) {
                    $original = $name;
                    $kind = 'ORIGINAL';
                }

                if ($original === null) {
                    continue;
                }

                $queueCandidates++;
                $stats['candidates']++;

                $key = 'DU_GR_' . $qid . '/' . $original;
                $manifest->execute([$key, $qid]);
                $record = $manifest->fetch();

                if (!$record) {
                    $stats['missing_manifest']++;
                    echo "$kind=NO_MANIFEST_REVIEW_REQUIRED\n";
                    continue;
                }

                if (!preg_match(
                    '/^[a-f0-9]{64}$/D',
                    (string)$record['checksum']
                )) {
                    $stats['unverified']++;
                    echo "$kind=INVALID_MANIFEST_HASH\n";
                    continue;
                }

                $result = dialupRecoveryHash(
                    $ftp,
                    $dir . '/' . $name,
                    $record['checksum']
                );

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
                    $stats['mismatches']++;
                    echo "$kind=CONTENT_MISMATCH_REVIEW_REQUIRED\n";
                } else {
                    $stats['unverified']++;
                    echo "$kind=$result\n";
                }
            }

            echo "CANDIDATES=$queueCandidates\n";
            echo "SCAN=PASS\n";

        } catch (Throwable $e) {
            $stats['errors']++;
            echo "SCAN=FAILED\n";
        } finally {
            if ($ftp !== false) {
                @ftp_close($ftp);
            }
        }
    }

    echo "\n=== RECOVERY SUMMARY ===\n";

    foreach ($stats as $key => $value) {
        echo strtoupper($key) . '=' . $value . "\n";
    }

    echo "AUTOMATIC_DELETE=DISABLED\n";
    echo "FTP_WRITES=NONE\n";
    echo "DATABASE_WRITES=NONE\n";

    exit($stats['errors'] === 0 ? 0 : 1);

} catch (Throwable $e) {
    fwrite(STDERR, "RECOVERY_INTERNAL_ERROR\n");
    exit(1);
}
