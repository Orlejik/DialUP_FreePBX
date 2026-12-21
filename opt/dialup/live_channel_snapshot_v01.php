<?php
// Dial Up Live Channel Snapshot V01
// PHP 7.4 / Asterisk 16
// READ ONLY: AMI CoreShowChannels.
// Publishes only Call IDs and snapshot metadata.

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require_once '/opt/dialup/ami_client.php';

$started = microtime(true);
$ami = null;

try {
    $ami = new DialupAmiClient();

    $channels = $ami->coreShowChannels();

    if (!is_array($channels)) {
        throw new RuntimeException('Invalid channel response');
    }

    $found = [];

    foreach ($channels as $channel) {
        if (!is_array($channel)) {
            continue;
        }

        foreach (['Uniqueid', 'Linkedid'] as $field) {
            $value = (string)($channel[$field] ?? '');

            if (preg_match(
                '/^dialup-([1-9][0-9]*)-[ab]$/D',
                $value,
                $matches
            )) {
                $found[$matches[1]] = true;
            }
        }
    }

    $data = [
        'status' => 'ok',
        'checked_at' => date('c'),
        'checked_at_unix' => time(),
        'elapsed_ms' => (int)round(
            (microtime(true) - $started) * 1000
        ),
        'asterisk_channels' => count($channels),
        'dialup_calls_detected' => count($found),
        'call_ids' => array_map(
            'intval',
            array_keys($found)
        )
    ];

    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
    );

    if ($json === false) {
        throw new RuntimeException('JSON encoding failed');
    }

    $path = '/run/dialup-live-channels.json';
    $tmp = tempnam('/run', '.dialup-live-');

    if ($tmp === false) {
        throw new RuntimeException('Cannot create snapshot');
    }

    try {
        if (
            file_put_contents($tmp, $json . "\n") === false ||
            !chmod($tmp, 0644) ||
            !rename($tmp, $path)
        ) {
            throw new RuntimeException('Cannot publish snapshot');
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }

    echo "SNAPSHOT OK: " .
        count($found) . " Dial Up calls, " .
        count($channels) . " Asterisk channels\n";

} catch (Throwable $e) {
    error_log(
        'DialUp Live Channel Snapshot: ' .
        $e->getMessage()
    );

    fwrite(STDERR, "SNAPSHOT FAILED\n");
    exit(1);

} finally {
    if ($ami !== null) {
        $ami->close();
    }
}
