<?php

// FreePBX database connection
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

$config = parse_ini_file('/etc/dialup/ftp.ini');

if ($config === false) {
    exit("ERROR: Cannot read FTP configuration\n");
}

$host = $config['host'];
$baseDir = $config['directory'];
$username = $config['username'];
$password = $config['password'];
$port = (int)$config['port'];

$conn = @ftp_connect($host, $port, 10);

if (!$conn) {
    exit("ERROR: FTP connection failed\n");
}

if (!@ftp_login($conn, $username, $password)) {
    ftp_close($conn);
    exit("ERROR: FTP authentication failed\n");
}

unset($password);
ftp_pasv($conn, true);

$folders = @ftp_nlist($conn, $baseDir);

if ($folders === false) {
    ftp_close($conn);
    exit("ERROR: Cannot list base directory\n");
}

$total = 0;

foreach ($folders as $folderPath) {

    $folder = basename(rtrim($folderPath, '/'));

    // Folder: DU_GR_115_20261013_079305150
    if (!preg_match(
        '/^DU_GR_(\d+)_(\d{8})_(0\d{8})$/',
        $folder,
        $folderData
    )) {
        continue;
    }

    $folderGroup = $folderData[1];
    $folderDate = $folderData[2];
    $folderPhone = $folderData[3];

    $files = @ftp_nlist($conn, $baseDir . '/' . $folder);

    if ($files === false) {
        echo "WARNING: Cannot list folder $folder\n";
        continue;
    }

    foreach ($files as $filePath) {

        $filename = basename($filePath);

        // File: DU_GR_115_20261013_4567894_079305150.csv
        if (!preg_match(
            '/^DU_GR_(\d+)_(\d{8})_(\d+)_(0\d{8})\.csv$/',
            $filename,
            $fileData
        )) {
            echo "SKIP: $filename\n";
            continue;
        }

        $group = $fileData[1];
        $date = $fileData[2];
        $eventId = $fileData[3];
        $phone = $fileData[4];

        if (
            $group !== $folderGroup ||
            $date !== $folderDate ||
            $phone !== $folderPhone
        ) {
            echo "ERROR: Folder/file mismatch: $filename\n";
            continue;
        }

        $dateObj = DateTimeImmutable::createFromFormat('!Ymd', $date);

        if (!$dateObj || $dateObj->format('Ymd') !== $date) {
            echo "ERROR: Invalid date: $filename\n";
            continue;
        }

        echo "IMPORT CANDIDATE:\n";
        echo "  Group:    $group\n";
        echo "  Date:     $date\n";
        echo "  Event ID: $eventId\n";
        echo "  Phone:    $phone\n";
        echo "  Folder:   $folder\n";
        echo "  File:     $filename\n\n";

	$sourceFile = $folder . '/' . $filename;

	$sql = "
	    INSERT IGNORE INTO dialup_jobs (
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
	        :source_file,
	        :group_id,
	        :event_id,
	        :phone,
	        :list_date,
	        'pending',
	        0,
	        0,
	        NOW(),
	        NOW()
	    )
	";

	$stmt = $db->prepare($sql);

	$stmt->execute([
	    ':source_file' => $sourceFile,
	    ':group_id' => $group,
	    ':event_id' => $eventId,
	    ':phone' => $phone,
	    ':list_date' => $dateObj->format('Y-m-d')
	]);

	if ($stmt->rowCount() === 1) {
	    echo "DB: INSERTED\n";
	} else {
	    echo "DB: ALREADY EXISTS OR IGNORED\n";
	}
  
        $total++;
    }
}

ftp_close($conn);

echo "TOTAL VALID FILES: $total\n";
