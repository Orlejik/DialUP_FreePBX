<?php

// Dial Up GSM Channel Monitor V01.
// Read-only. PHP 7.4 compatible.
// Reports observed SIP channels, NOT guaranteed free GSM capacity.

require_once '/opt/dialup/ami_client.php';

function dialupGetGsmChannelSnapshot(PDO $db, DialupAmiClient $ami): array
{
    $stmt = $db->query("
        SELECT trunkid, channelid, name
        FROM trunks
        WHERE tech = 'sip'
          AND disabled = 'off'
          AND channelid IS NOT NULL
          AND channelid <> ''
    ");

    $trunks = [];

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $peer = (string)$row['channelid'];

        $trunks[$peer] = [
            'trunk_id' => (int)$row['trunkid'],
            'name' => (string)$row['name'],
            'active_channels' => 0,
            'channels' => []
        ];
    }

    $channels = $ami->coreShowChannels();
    $unmatched = [];

    foreach ($channels as $channel) {
        $name = (string)($channel['Channel'] ?? '');

        if (!preg_match('~^SIP/([^-]+)-~', $name, $matches)) {
            continue;
        }

        $peer = $matches[1];

        if (!isset($trunks[$peer])) {
            $unmatched[] = $name;
            continue;
        }

        $trunks[$peer]['active_channels']++;

        $trunks[$peer]['channels'][] = [
            'channel' => $name,
            'uniqueid' => (string)($channel['Uniqueid'] ?? ''),
            'linkedid' => (string)($channel['Linkedid'] ?? '')
        ];
    }

    return [
        'snapshot_at' => date('c'),
        'trunks' => $trunks,
        'unmatched_sip_channels' => $unmatched
    ];
}
