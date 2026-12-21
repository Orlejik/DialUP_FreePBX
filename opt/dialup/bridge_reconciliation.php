<?php

// Dial Up Bridge Reconciliation v0.1
// Pure analysis. No database writes or AMI actions.

function dialupInspectActiveBridges(
    int $callId,
    array $channels
): array {
    if ($callId <= 0) {
        throw new InvalidArgumentException('Invalid call ID');
    }

    $roots = [
        'dialup-' . $callId . '-a',
        'dialup-' . $callId . '-b'
    ];

    $matched = [];
    $bridges = [];

    foreach ($channels as $channel) {
        $uniqueId = (string)($channel['Uniqueid'] ?? '');
        $linkedId = (string)($channel['Linkedid'] ?? '');

        if (!in_array($uniqueId, $roots, true) &&
            !in_array($linkedId, $roots, true)) {
            continue;
        }

        $bridgeId = (string)($channel['BridgeId'] ?? '');

        $matched[] = [
            'channel' => (string)($channel['Channel'] ?? ''),
            'uniqueid' => $uniqueId,
            'linkedid' => $linkedId,
            'state' => (string)($channel['ChannelStateDesc'] ?? ''),
            'bridge_id' => $bridgeId
        ];

        if ($bridgeId !== '') {
            if (!isset($bridges[$bridgeId])) {
                $bridges[$bridgeId] = [];
            }

            $bridges[$bridgeId][] = $uniqueId;
        }
    }

    $sharedBridges = [];

    foreach ($bridges as $bridgeId => $members) {
        if (count(array_unique($members)) >= 2) {
            $sharedBridges[] = $bridgeId;
        }
    }

    return [
        'call_id' => $callId,
        'matched_channels' => count($matched),
        'channels' => $matched,
        'shared_bridges' => $sharedBridges,
        'state' => count($matched) === 0
            ? 'NO_ACTIVE_CHANNELS'
            : 'ACTIVE_CHANNELS_FOUND'
    ];
}
