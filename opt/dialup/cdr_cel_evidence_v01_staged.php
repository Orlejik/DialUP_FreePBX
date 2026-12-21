<?php
// Dial Up CDR/CEL Evidence Classifier V01
// Pure classification: no DB, AMI or filesystem operations.
// PHP 7.4 compatible.

function dialupClassifyCdrCelEvidence(
    int $callId,
    array $cdrRows,
    array $celRows
): array {

    $review = function (string $reason): array {
        return [
            'classification' => 'REQUIRES_REVIEW',
            'reason' => $reason
        ];
    };

    if ($callId <= 0) {
        return $review('invalid_call_id');
    }

    $rootA = "dialup-{$callId}-a";
    $rootB = "dialup-{$callId}-b";

    // A single client-leg CDR must provide a known disposition.
    if (count($cdrRows) !== 1) {
        return $review('cdr_not_unique');
    }

    $cdr = $cdrRows[0];

    if (
        ($cdr['uniqueid'] ?? '') !== $rootB ||
        ($cdr['linkedid'] ?? '') !== $rootA
    ) {
        return $review('cdr_identity_mismatch');
    }

    $disposition = strtoupper(
        trim((string)($cdr['disposition'] ?? ''))
    );

    if (!in_array($disposition, ['BUSY', 'NO ANSWER'], true)) {
        return $review('cdr_disposition_not_supported');
    }

    if (
        !isset($cdr['billsec']) ||
        !is_numeric($cdr['billsec']) ||
        (int)$cdr['billsec'] !== 0
    ) {
        return $review('cdr_billsec_conflict');
    }

    // A full CEL snapshot is mandatory.
    if (count($celRows) < 5 || count($celRows) >= 101) {
        return $review('cel_missing_or_truncated');
    }

    $channels = [];
    $linkedEndCount = 0;
    $linkedEndTime = null;
    $firstStartTime = null;
    $lastChannelEndTime = null;

    foreach ($celRows as $event) {
        if (($event['linkedid'] ?? '') !== $rootA) {
            return $review('cel_linkedid_mismatch');
        }

        $type = (string)($event['eventtype'] ?? '');
        $uniqueId = (string)($event['uniqueid'] ?? '');
        $eventTime = (string)($event['eventtime'] ?? '');

        if ($eventTime === '') {
            return $review('cel_eventtime_missing');
        }

        if (in_array($type, [
            'ANSWER',
            'BRIDGE_ENTER'
        ], true)) {
            return $review('answer_or_bridge_detected');
        }

        if ($type === 'LINKEDID_END') {
            $linkedEndCount++;
            $linkedEndTime = $eventTime;
            continue;
        }

        if (!in_array($type, [
            'CHAN_START',
            'CHAN_END',
            'HANGUP'
        ], true)) {
            continue;
        }

        if ($uniqueId === '') {
            return $review('cel_channel_identity_missing');
        }

        if (!isset($channels[$uniqueId])) {
            $channels[$uniqueId] = [
                'CHAN_START' => 0,
                'CHAN_END' => 0,
                'HANGUP' => 0,
                'started_at' => null,
                'ended_at' => null
            ];
        }

        $channels[$uniqueId][$type]++;

        if ($type === 'CHAN_START') {
            $channels[$uniqueId]['started_at'] = $eventTime;

            if (
                $firstStartTime === null ||
                $eventTime < $firstStartTime
            ) {
                $firstStartTime = $eventTime;
            }
        }

        if ($type === 'CHAN_END') {
            $channels[$uniqueId]['ended_at'] = $eventTime;

            if (
                $lastChannelEndTime === null ||
                $eventTime > $lastChannelEndTime
            ) {
                $lastChannelEndTime = $eventTime;
            }
        }
    }

    if ($linkedEndCount !== 1) {
        return $review('linkedid_end_not_unique');
    }

    if (
        count($channels) < 2 ||
        !isset($channels[$rootA], $channels[$rootB])
    ) {
        return $review('required_channels_missing');
    }

    foreach ($channels as $channel) {
        if (
            $channel['CHAN_START'] !== 1 ||
            $channel['CHAN_END'] !== 1 ||
            $channel['HANGUP'] !== 1
        ) {
            return $review('channel_lifecycle_incomplete');
        }

        if ($channel['started_at'] > $channel['ended_at']) {
            return $review('channel_time_conflict');
        }
    }

    if (
        $linkedEndTime === null ||
        $lastChannelEndTime === null ||
        $firstStartTime === null ||
        $linkedEndTime < $lastChannelEndTime
    ) {
        return $review('terminal_event_time_conflict');
    }

    $cdrTime = (string)($cdr['calldate'] ?? '');

    if (
        $cdrTime === '' ||
        $cdrTime < $firstStartTime ||
        $cdrTime > $linkedEndTime
    ) {
        return $review('cdr_time_conflict');
    }

    return [
        'classification' => $disposition === 'BUSY'
            ? 'EVIDENCE_BUSY'
            : 'EVIDENCE_NO_ANSWER',
        'reason' => 'cdr_cel_consistent',
        'ended_at' => $linkedEndTime,
        'channels_verified' => count($channels)
    ];
}