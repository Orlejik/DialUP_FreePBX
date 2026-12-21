<?php

// Dial Up Listener heartbeat v0.1
// PHP 7.4 compatible.

function dialupWriteListenerV07Heartbeat(string $mode): void
{
    if ($mode !== 'managed-queues') {
        return;
    }

    $file = '/var/run/dialup-listener-v07-heartbeat.json';
    $tmp = $file . '.' . getmypid() . '.tmp';

    $data = json_encode([
        'pid' => getmypid(),
        'mode' => $mode,
        'updated_at' => time()
    ], JSON_UNESCAPED_SLASHES);

    if ($data === false ||
        file_put_contents($tmp, $data, LOCK_EX) === false ||
        !rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Cannot update Listener heartbeat');
    }
}

function dialupIsListenerV07Ready(int $maxAge = 45): bool
{
    $file = '/var/run/dialup-listener-v07-heartbeat.json';

    if (!is_file($file)) {
        return false;
    }

    $data = json_decode((string)@file_get_contents($file), true);

    if (!is_array($data) ||
        ($data['mode'] ?? '') !== 'managed-queues' ||
        !isset($data['pid'], $data['updated_at'])) {
        return false;
    }

    $pid = (int)$data['pid'];
    $age = time() - (int)$data['updated_at'];

    if ($pid <= 0 || $age < 0 || $age > $maxAge) {
        return false;
    }

    $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');

    if (!is_string($cmdline) || $cmdline === '') {
        return false;
    }

    $args = array_values(array_filter(
        explode("\0", $cmdline),
        'strlen'
    ));

    return in_array(
        '/opt/dialup/ami_listener_v07_gsm_work.php',
        $args,
        true
    ) && in_array('--managed-queues', $args, true);
}
