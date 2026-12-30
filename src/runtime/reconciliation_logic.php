<?php

// Dial Up Reconciliation Logic v0.1
// Pure functions. No database or AMI operations.

function dialupDetectCallState(
    int $callId,
    string $status,
    array $channels
): string {
    if ($callId <= 0) {
        throw new InvalidArgumentException('Invalid call ID');
    }

    $expected = [
        "dialup-{$callId}-a",
        "dialup-{$callId}-b"
    ];

    foreach ($channels as $channel) {
        $uniqueId = (string)($channel['Uniqueid'] ?? '');
        $linkedId = (string)($channel['Linkedid'] ?? '');

        if (in_array($uniqueId, $expected, true) ||
            in_array($linkedId, $expected, true)) {
            return 'ACTIVE_CHANNELS_FOUND';
        }
    }

    if ($status === 'reserved') {
        return 'RESERVATION_REQUIRES_REVIEW';
    }

    return 'NO_ACTIVE_CHANNELS_REQUIRES_REVIEW';
}
