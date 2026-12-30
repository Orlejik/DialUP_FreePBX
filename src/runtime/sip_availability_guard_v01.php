<?php

function dialupSipPeerAvailable(array $response, string $extension): bool
{
    if (!preg_match('/^[0-9]{2,20}$/D', $extension)) {
        return false;
    }

    if (($response['Response'] ?? '') !== 'Success' ||
        ($response['Channeltype'] ?? '') !== 'SIP' ||
        (string)($response['ObjectName'] ?? '') !== $extension ||
        ($response['Dynamic'] ?? '') !== 'Y') {
        return false;
    }

    $ip = (string)($response['Address-IP'] ?? '');

    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }

    $port = (string)($response['Address-Port'] ?? '');

    if (!ctype_digit($port) ||
        (int)$port < 1 ||
        (int)$port > 65535) {
        return false;
    }

    if (!preg_match(
        '/^OK \([0-9]+(?:\.[0-9]+)? ms\)$/D',
        trim((string)($response['Status'] ?? ''))
    )) {
        return false;
    }

    $expire = (string)($response['RegExpire'] ?? '');

    if (!preg_match('/^[1-9][0-9]* seconds?$/D', $expire)) {
        return false;
    }

    return true;
}
