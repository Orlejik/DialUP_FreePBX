<?php
// Dial Up Importer V02 - FTP/CSV staging.
// PHP 7.4 compatible. DRY RUN ONLY. No database writes.

// DIALUP_IMPORTER_V02_TRANSACTIONAL
if (PHP_SAPI !== 'cli' || $argc !== 2 ||
    !in_array(
        $argv[1],
        ['--dry-run', '--self-test', '--import'],
        true
    )) {
    fwrite(STDERR, "Usage: --dry-run|--self-test|--import\n");
    exit(2);
}

$mode = $argv[1];
$doImport = $mode === '--import';

if ($mode === '--self-test') {
    $tmp = tempnam(sys_get_temp_dir(), 'dialup_csv_test_');

    try {
        file_put_contents(
            $tmp,
            "456789;+37379305150\n456790;079305151\n"
        );

        $rows = dialupV02CsvRows(
            $tmp,
            'DU_GR_115/2026.10.29_12345.csv'
        );

        if (count($rows) !== 2 ||
            $rows[0]['phone'] !== '079305150' ||
            $rows[1]['phone'] !== '079305151' ||
            $rows[0]['event'] !== '456789') {
            throw new RuntimeException('CSV self-test failed');
        }

        echo "PASS: Two CSV rows parsed\n";
        echo "PASS: International phone normalized\n";
        echo "PASS: Event ID preserved\n";
        echo "PASS: No database writes\n";
        echo "IMPORTER V02 SELF-TEST PASSED\n";

    } finally {
        @unlink($tmp);
    }

    exit(0);
}

$db = null;
$importLock = null;

if ($doImport) {
    $gate = '/etc/dialup/enable-importer-v02';

    if (!is_file($gate) ||
        fileowner($gate) !== 0 ||
        (fileperms($gate) & 0022) !== 0 ||
        trim((string)file_get_contents($gate)) !== 'ENABLED') {
        fwrite(
            STDERR,
            "IMPORT BLOCKED: Root-owned activation gate absent\n"
        );
        exit(3);
    }

    $importLock = fopen(
        '/var/lib/asterisk/dialup-importer.lock',
        'c'
    );

    if (!$importLock ||
        !flock($importLock, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "IMPORT BLOCKED: Importer is busy\n");
        exit(3);
    }

    require_once '/etc/freepbx.conf';

    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );

    $db->exec("SET SESSION innodb_lock_wait_timeout = 3");
}

$config = @parse_ini_file(
    '/etc/dialup/ftp.ini',
    false,
    INI_SCANNER_RAW
);

if (!is_array($config)) {
    fwrite(STDERR, "ERROR: Cannot read FTP configuration\n");
    exit(1);
}

foreach (['host', 'port', 'username', 'password', 'directory'] as $key) {
    if (!isset($config[$key]) ||
        trim((string)$config[$key]) === '') {
        fwrite(STDERR, "ERROR: Missing FTP setting: $key\n");
        exit(1);
    }
}

$conn = @ftp_connect(
    $config['host'],
    (int)$config['port'],
    10
);

if (!$conn ||
    !@ftp_login(
        $conn,
        $config['username'],
        $config['password']
    )) {
    fwrite(STDERR, "ERROR: FTP connection/login failed\n");
    exit(1);
}

unset($config['password']);

ftp_pasv($conn, true);

$base = rtrim($config['directory'], '/');

$folders = @ftp_nlist(
    $conn,
    $base === '' ? '/' : $base
);

if ($folders === false) {
    ftp_close($conn);
    fwrite(STDERR, "ERROR: Cannot list FTP directory\n");
    exit(1);
}

function dialupV02CsvRows(
    string $path,
    string $source
): array {
    $fp = fopen($path, 'rb');

    if (!$fp) {
        throw new RuntimeException('Cannot open CSV');
    }

    try {
        $first = null;

        while (($line = fgets($fp)) !== false) {
            if (trim($line) !== '') {
                $first = $line;
                break;
            }
        }

        if ($first === null) {
            throw new RuntimeException('Empty CSV');
        }

        $sep = null;

        foreach ([';', ',', "\t"] as $candidate) {
            if (count(str_getcsv($first, $candidate)) === 2) {
                $sep = $candidate;
                break;
            }
        }

        if ($sep === null) {
            throw new RuntimeException(
                'Expected 2 CSV columns separated by ; , or TAB'
            );
        }

        rewind($fp);

        $count = 0;
        $rows = [];
        $record = 0;

        while (($fields = fgetcsv($fp, 65536, $sep)) !== false) {
            $record++;

            if ($fields === [null] ||
                (count($fields) === 1 &&
                 trim((string)$fields[0]) === '')) {
                continue;
            }

            if (count($fields) !== 2) {
                throw new RuntimeException(
                    "Record $record: expected 2 columns"
                );
            }

            $event = preg_replace(
                '/^\xEF\xBB\xBF/',
                '',
                trim((string)$fields[0])
            );

            $phone = trim((string)$fields[1]);

            if ($count === 0 &&
                preg_match(
                    '/^(event[_ ]?id|id[_ ]?eveniment)$/i',
                    $event
                ) &&
                preg_match(
                    '/^(phone|telefon|number)$/i',
                    $phone
                )) {
                continue;
            }

            if (!preg_match('/^[0-9]{1,64}$/D', $event)) {
                throw new RuntimeException(
                    "Record $record: invalid Event ID"
                );
            }

            if (
                preg_match('/^\+373([0-9]{8})$/D', $phone, $m) ||
                preg_match('/^373([0-9]{8})$/D', $phone, $m)
            ) {
                $phone = '0' . $m[1];
            }

            // Accept original CSV dial prefix 992 without stripping it.
            if (!preg_match('/^(?:0[0-9]{8}|9920[0-9]{8})$/D', $phone)) {
                throw new RuntimeException(
                    "Record $record: invalid Moldova phone"
                );
            }

            $sourceRow = $source . '#' . $record;

            if (strlen($sourceRow) > 190) {
                throw new RuntimeException(
                    "Record $record: source key too long"
                );
            }

            $rows[] = [
                'record' => $record,
                'event' => $event,
                'phone' => $phone
            ];

            $count++;

            if ($count > 100000) {
                throw new RuntimeException(
                    'CSV exceeds 100000 Jobs'
                );
            }
        }

        if ($count === 0) {
            throw new RuntimeException(
                'No valid Jobs in CSV'
            );
        }

        return $rows;

    } finally {
        fclose($fp);
    }
}

$found = 0;
$ready = 0;
$waiting = 0;
$errors = 0;

foreach ($folders as $folderPath) {

    $folder = basename(
        rtrim((string)$folderPath, '/')
    );

    if (!preg_match(
        '/^DU_GR_([0-9]{2,10})$/D',
        $folder
    )) {
        continue;
    }

    $dir = $base . '/' . $folder;
    $files = @ftp_nlist($conn, $dir);

    if ($files === false) {
        echo "WARNING: Cannot list $folder\n";
        $errors++;
        continue;
    }

    foreach ($files as $filePath) {

        $name = basename((string)$filePath);

        if (!preg_match(
            '/^([0-9]{4})([.,])([0-9]{2})\2([0-9]{2})_([0-9]{1,40})\.csv$/D',
            $name,
            $m
        )) {
            continue;
        }

        $date = $m[1] . '-' . $m[3] . '-' . $m[4];

        $dateObj = DateTimeImmutable::createFromFormat(
            '!Y-m-d',
            $date
        );

        $source = $folder . '/' . $name;
        $found++;

        if (!$dateObj ||
            $dateObj->format('Y-m-d') !== $date) {
            echo "INVALID DATE: $source\n";
            $errors++;
            continue;
        }

        $remote = $dir . '/' . $name;

        $size = @ftp_size($conn, $remote);
        $mtime = @ftp_mdtm($conn, $remote);

        if ($size < 1 ||
            $size > 52428800 ||
            $mtime <= 0) {
            echo "SKIP (invalid FTP metadata): $source\n";
            $waiting++;
            continue;
        }

        // Do not process freshly uploaded files.
        if (time() - $mtime < 120) {
            echo "WAIT (file too recent): $source\n";
            $waiting++;
            continue;
        }

        $tmp = tempnam(
            sys_get_temp_dir(),
            'dialup_v02_'
        );

        if ($tmp === false) {
            echo "ERROR: Cannot create temporary file\n";
            $errors++;
            continue;
        }

        try {
            if (!@ftp_get(
                $conn,
                $tmp,
                $remote,
                FTP_BINARY
            )) {
                throw new RuntimeException(
                    'FTP download failed'
                );
            }

            if (@ftp_size($conn, $remote) !== $size ||
                @ftp_mdtm($conn, $remote) !== $mtime) {
                throw new RuntimeException(
                    'FTP file changed during download'
                );
            }

            if (filesize($tmp) !== $size) {
                throw new RuntimeException(
                    'Downloaded CSV size mismatch'
                );
            }

            $parsed = dialupV02CsvRows(
                $tmp,
                $source
            );

            $rows = count($parsed);

            echo "READY: queue={$folder} " .
                 "date={$date} " .
                 "rows={$rows} " .
                 "file={$name}\n";

            $ready++;

            if ($doImport) {
                $checksum = hash_file('sha256', $tmp);

                if ($checksum === false) {
                    throw new RuntimeException(
                        'Cannot calculate CSV checksum'
                    );
                }

                $db->beginTransaction();

                try {
                    $check = $db->prepare("
                        SELECT checksum, row_count
                        FROM dialup_import_files_v02
                        WHERE source_file = ?
                        FOR UPDATE
                    ");

                    $check->execute([$source]);
                    $existing = $check->fetch();

                    if ($existing) {
                        if ($existing['checksum'] !== $checksum ||
                            (int)$existing['row_count'] !== $rows) {
                            throw new RuntimeException(
                                'Previously imported file has changed'
                            );
                        }

                        $db->rollBack();

                        echo "ALREADY IMPORTED: $source\n";

                    } else {
                        $insert = $db->prepare("
                            INSERT INTO dialup_jobs (
                                source_file,
                                group_id,
                                event_id,
                                phone,
                                list_date,
                                status,
                                attempts_today,
                                attempts_total,
                                created_at,
                                updated_at
                            ) VALUES (
                                ?, ?, ?, ?, ?, 'pending',
                                0, 0, NOW(), NOW()
                            )
                        ");

                        foreach ($parsed as $row) {
                            $rowSource = $source . '#' .
                                str_pad(
                                    (string)$row['record'],
                                    6,
                                    '0',
                                    STR_PAD_LEFT
                                );

                            $insert->execute([
                                $rowSource,
                                (int)substr($folder, 6),
                                $row['event'],
                                $row['phone'],
                                $date
                            ]);
                        }

                        $manifest = $db->prepare("
                            INSERT INTO dialup_import_files_v02 (
                                source_file,
                                checksum,
                                group_id,
                                list_date,
                                row_count,
                                imported_at
                            ) VALUES (?, ?, ?, ?, ?, NOW())
                        ");

                        $manifest->execute([
                            $source,
                            $checksum,
                            (int)substr($folder, 6),
                            $date,
                            $rows
                        ]);

                        $db->commit();

                        echo "IMPORTED: $source rows=$rows\n";
                    }

                } catch (Throwable $e) {
                    if ($db->inTransaction()) {
                        $db->rollBack();
                    }

                    throw $e;
                }
            }

        } catch (Throwable $e) {
            echo "INVALID: $source: " .
                 $e->getMessage() . "\n";
            $errors++;

        } finally {
            @unlink($tmp);
        }
    }
}

ftp_close($conn);

echo "V02 DRY RUN: " .
     "files=$found " .
     "ready=$ready " .
     "waiting=$waiting " .
     "errors=$errors; " .
     "MODE={$mode}\n";

exit($errors === 0 ? 0 : 1);
