<?php
// DIALUP_RECOVERY_RUNNER_V01
// PHP 7.4, CLI only.
// Independent process; never owns the importer lock.
// Only Recovery Executor V02 can perform deletion.
// No database writes or cron modifications.

if (
    PHP_SAPI !== 'cli' ||
    $argc !== 2 ||
    !in_array($argv[1], ['--scan', '--recover'], true)
) {
    fwrite(STDERR, "Usage: --scan|--recover\n");
    exit(2);
}

$recover = $argv[1] === '--recover';

function dialupRunnerGate(): bool
{
    if (file_exists('/etc/dialup/enable-importer-v02')) {
        return false;
    }

    $path = '/etc/dialup/enable-importer-v03';

    if (!is_file($path) || fileowner($path) !== 0) {
        return false;
    }

    $permissions = fileperms($path);

    return $permissions !== false
        && ($permissions & 0022) === 0
        && trim((string)@file_get_contents($path))
            === 'ENABLED';
}

// Fail before connecting to MySQL or any FTP server.
if ($recover && !dialupRunnerGate()) {
    fwrite(
        STDERR,
        "RECOVERY_BLOCKED: V02_ACTIVE_OR_V03_DISABLED\n"
    );
    exit(3);
}

require_once '/etc/freepbx.conf';
require_once '/opt/dialup/queue_source_crypto_v03.php';
require_once '/opt/dialup/ftp_file_selector_v01.php';
require_once '/opt/dialup/ftp_recovery_executor_v02.php';

$stats = [
    'queues' => 0,
    'candidates' => 0,
    'recovered' => 0,
    'review' => 0,
    'busy' => 0,
    'errors' => 0
];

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

    // Recovery is applicable only to enabled, managed queues
    // where automatic deletion is explicitly configured.
    $sources = $db->query("
        SELECT s.queue_id,
               s.uri_ciphertext,
               s.update_period_seconds,
               s.delete_after_import
        FROM dialup_queue_sources s
        JOIN dialup_managed_queues mq
          ON mq.queue_id = s.queue_id
        JOIN dialup_group_settings gs
          ON gs.group_id = s.queue_id
        WHERE mq.is_managed = 1
          AND s.enabled = 1
          AND s.delete_after_import = 1
        ORDER BY s.queue_id
    ")->fetchAll();

    foreach ($sources as $source) {
        $ftp = false;

        try {
            if ($recover && !dialupRunnerGate()) {
                throw new RuntimeException('ACTIVATION_CHANGED');
            }

            $qid = (int)$source['queue_id'];
            $period = (int)$source['update_period_seconds'];
            $ciphertext = (string)$source['uri_ciphertext'];

            if ($qid < 1 || $qid > 999999999 ||
                $period < 60 || $period > 86400 ||
                $ciphertext === '') {
                throw new RuntimeException('INVALID_SOURCE_CONFIG');
            }

            $uri = dialupQueueSourceDecrypt(
                $ciphertext,
                $qid,
                '/etc/dialup/queue_source.key'
            );

            $cfg = dialupQueueSourceParseUri($uri);
            unset($uri);

            if ((int)$cfg['folder_queue_id'] !== $qid) {
                throw new RuntimeException('FOLDER_MISMATCH');
            }

            $dir = rtrim((string)$cfg['path'], '/');

            if (basename($dir) !== 'DU_GR_' . $qid ||
                strpos($dir, '..') !== false ||
                strpos($dir, "\0") !== false) {
                throw new RuntimeException('DIRECTORY_MISMATCH');
            }

            // Both FTP endpoint and credentials come from the
            // authenticated queue-specific encrypted source.
            $ftp = @ftp_connect(
                $cfg['host'],
                (int)$cfg['port'],
                10
            );

            if (!$ftp) {
                throw new RuntimeException('FTP_CONNECT_FAILED');
            }

            @ftp_set_option($ftp, FTP_TIMEOUT_SEC, 10);

            $loggedIn = @ftp_login(
                $ftp,
                $cfg['username'],
                $cfg['password']
            );

            unset($cfg['password']);

            if (!$loggedIn) {
                throw new RuntimeException('FTP_LOGIN_FAILED');
            }

            if (!@ftp_pasv($ftp, true)) {
                throw new RuntimeException('FTP_PASSIVE_FAILED');
            }

            $entries = @ftp_nlist($ftp, $dir);

            if ($entries === false) {
                throw new RuntimeException('FTP_LIST_FAILED');
            }

            sort($entries, SORT_STRING);
            $stats['queues']++;

            echo "QUEUE=$qid FTP_LIST=PASS\n";

            foreach ($entries as $entry) {
                $name = basename(rtrim((string)$entry, '/'));
                $kind = null;
                $originalName = $name;

                if (preg_match(
                    '/^\.([0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv)' .
                    '\.dialup-delete-[a-f0-9]{32}$/D',
                    $name,
                    $matches
                )) {
                    $kind = 'QUARANTINE';
                    $originalName = $matches[1];
                } elseif (preg_match(
                    '/^[0-9]{4}\.[0-9]{2}\.[0-9]{2}_[0-9]{1,40}\.csv$/D',
                    $name
                )) {
                    $kind = 'ORIGINAL';
                } else {
                    continue;
                }

                if (!dialupFtpEligibleFile(
                    'DU_GR_' . $qid,
                    $originalName,
                    $qid,
                    true,
                    dialupFtpToday()
                )) {
                    continue;
                }

                $stats['candidates']++;

                if (!$recover) {
                    echo "CANDIDATE=$kind ACTION=SCAN_ONLY\n";
                    continue;
                }

                if (!dialupRunnerGate()) {
                    throw new RuntimeException('ACTIVATION_CHANGED');
                }

                // The executor obtains and releases the
                // shared production importer lock itself.
                // Never acquire that lock in this runner.
                $result = dialupV03RecoveryExecute(
                    $db,
                    $ftp,
                    $qid,
                    $dir,
                    $name,
                    $kind,
                    $ciphertext,
                    $period,
                    true
                );

                if ($result === 'RECOVERY_DELETED') {
                    $stats['recovered']++;
                    echo "RECOVERY=DELETED KIND=$kind\n";
                } elseif ($result === 'RECOVERY_BUSY') {
                    $stats['busy']++;
                    echo "RECOVERY=BUSY\n";
                    break;
                } elseif (strpos($result, 'RECOVERY_DISABLED') === 0 ||
                          strpos($result, 'BLOCK_CONFIGURATION') === 0) {
                    throw new RuntimeException('RECOVERY_GUARD_BLOCKED');
                } else {
                    $stats['review']++;
                    echo "RECOVERY=$result KIND=$kind\n";
                }
            }
        } catch (Throwable $e) {
            $stats['errors']++;

            // Never print the FTP URI, username, password
            // or encrypted source contents.
            echo "QUEUE_ERROR=" .
                ($e->getMessage() === 'ACTIVATION_CHANGED'
                    ? 'ACTIVATION_CHANGED'
                    : 'RECOVERY_QUEUE_FAILED') . "\n";

            if ($recover && !dialupRunnerGate()) {
                break;
            }
        } finally {
            if ($ftp) {
                @ftp_close($ftp);
            }
        }
    }

    echo "\n=== RECOVERY RUNNER SUMMARY ===\n";

    foreach ($stats as $key => $value) {
        echo strtoupper($key) . "=$value\n";
    }

    echo "MODE=" . ($recover ? 'RECOVER' : 'SCAN') . "\n";
    echo "DATABASE_WRITES=NONE\n";

    if ($stats['errors'] > 0) {
        exit(1);
    }

    if ($stats['busy'] > 0) {
        exit(3);
    }

    exit(0);

} catch (Throwable $e) {
    fwrite(STDERR, "RECOVERY_RUNNER_FAILED\n");
    exit(1);
}
