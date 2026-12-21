<?php

$base = __DIR__;

$cryptoFile = $base . '/queue_source_crypto_v02.php';
$settingsFile = $base . '/queue_source_settings_v02.php';

function replaceOnce($source, $old, $new) {
    if (substr_count($source, $old) !== 1) {
        throw new RuntimeException(
            'Expected exactly one occurrence: ' . $old
        );
    }

    return str_replace($old, $new, $source);
}

$crypto = file_get_contents($cryptoFile);

$start = strpos(
    $crypto,
    "    if (!preg_match('/^[^"
);

$end = strpos(
    $crypto,
    '    $display =',
    $start === false ? 0 : $start
);

if ($start === false || $end === false || $end <= $start) {
    throw new RuntimeException(
        'Unable to locate original CSV validation'
    );
}

$folderValidation = <<<'CODE'
    // Folder must end with DU_GR_<queue_id>/.
    if (!preg_match(
        '~(?:^|/)DU_GR_([0-9]{2,10})/$~D',
        $path,
        $folderMatch
    )) {
        throw new InvalidArgumentException(
            'FTP folder must end with DU_GR_<queue_id>/'
        );
    }

    $folderQueueId = (int)$folderMatch[1];

    if ($folderQueueId <= 0) {
        throw new InvalidArgumentException(
            'Invalid FTP folder queue'
        );
    }

CODE;

$crypto = substr_replace(
    $crypto,
    $folderValidation,
    $start,
    $end - $start
);

$crypto = replaceOnce(
    $crypto,
    "'path' => \$path,",
    "'path' => \$path,\n        'folder_queue_id' => \$folderQueueId,"
);

$crypto = replaceOnce(
    $crypto,
    '    dialupQueueSourceParseUri($uri);' . "\n\n" .
    '    $key = dialupQueueSourceReadKey($keyFile);',
    '    $parsed = dialupQueueSourceParseUri($uri);' . "\n" .
    '    if ($parsed["folder_queue_id"] !== $queueId) {' . "\n" .
    '        throw new InvalidArgumentException("FTP folder queue mismatch");' . "\n" .
    '    }' . "\n\n" .
    '    $key = dialupQueueSourceReadKey($keyFile);'
);

$crypto = replaceOnce(
    $crypto,
    '    dialupQueueSourceParseUri($uri);' . "\n\n" .
    '    return $uri;',
    '    $parsed = dialupQueueSourceParseUri($uri);' . "\n" .
    '    if ($parsed["folder_queue_id"] !== $queueId) {' . "\n" .
    '        throw new RuntimeException("FTP folder queue mismatch");' . "\n" .
    '    }' . "\n\n" .
    '    return $uri;'
);

$settings = file_get_contents($settingsFile);

$settings = replaceOnce(
    $settings,
    "require_once __DIR__ . '/queue_source_crypto_v01.php';",
    "require_once __DIR__ . '/queue_source_crypto_v02.php';"
);

$settings = replaceOnce(
    $settings,
    '$parsed = dialupQueueSourceParseUri($uri);',
    '$parsed = dialupQueueSourceParseUri($uri);' . "\n" .
    '            if ($parsed["folder_queue_id"] !== $queueId) {' . "\n" .
    '                throw new RuntimeException(' . "\n" .
    '                    "FTP folder does not match selected queue"' . "\n" .
    '                );' . "\n" .
    '            }'
);

$settings = replaceOnce(
    $settings,
    'Configure the full FTP CSV address for this queue.',
    'Configure the FTP folder for this queue.'
);

$settings = replaceOnce(
    $settings,
    'Call Group URI Source',
    'Call Group FTP Folder URI'
);

$settings = replaceOnce(
    $settings,
    'ftp://user:password@server/path/queue115.csv',
    'ftp://user:password@server/DU_GR_115/'
);

$settings = replaceOnce(
    $settings,
    'Leave empty to keep the existing FTP URL.',
    'Leave empty to keep the existing FTP folder.'
);

$settings = replaceOnce(
    $settings,
    'Enter the complete FTP URL including credentials.',
    'Enter the FTP folder URL including credentials.'
);

if (file_put_contents($cryptoFile, $crypto) === false ||
    file_put_contents($settingsFile, $settings) === false) {
    throw new RuntimeException('Unable to write V02 modules');
}

echo "PASS: Folder URI validation prepared\n";
echo "PASS: Queue-to-folder binding prepared\n";
echo "PASS: FTP Settings V02 prepared\n";
