<?php

// Pure classifier. No database access or writes.
// Missing or ambiguous evidence always requires manual review.

function dialupClassifyAgentNoAnswer(
    int $callId,
    string $extension,
    array $cdr,
    array $cel
): array {
    $review = function ($reason) {
        return [
            'classification' => 'REQUIRES_REVIEW',
            'reason' => $reason
        ];
    };

    if ($callId <= 0 ||
        !preg_match('/^[0-9]{2,20}$/D', $extension)) {
        return $review('invalid_identity');
    }

    $rootA = "dialup-{$callId}-a";
    $rootB = "dialup-{$callId}-b";

    if (count($cdr) !== 2) {
        return $review('cdr_count_mismatch');
    }

    $cdrIds = [];

    foreach ($cdr as $row) {
        $id = (string)($row['uniqueid'] ?? '');
        $cdrIds[] = $id;

        if (($row['linkedid'] ?? '') !== $rootA ||
            strtoupper((string)($row['disposition'] ?? '')) !== 'ANSWERED' ||
            !isset($row['billsec']) ||
            (int)$row['billsec'] !== 0) {
            return $review('cdr_evidence_conflict');
        }
    }

    sort($cdrIds);

    if ($cdrIds !== [$rootA, $rootB]) {
        return $review('cdr_identity_mismatch');
    }

    if (count($cel) < 10 || count($cel) >= 101) {
        return $review('cel_missing_or_truncated');
    }

    $channels = [];
    $answered = [];
    $linkedEndCount = 0;
    $lastEnd = null;
    $linkedEndTime = null;
    $previousId = 0;
    $trunkFound = false;
    $trunkAnswered = false;
    $clientBridge = false;

    foreach ($cel as $row) {
        $id = (int)($row['id'] ?? 0);
        $type = (string)($row['eventtype'] ?? '');
        $uid = (string)($row['uniqueid'] ?? '');
        $name = (string)($row['channame'] ?? '');
        $time = (string)($row['eventtime'] ?? '');

        if ($id <= $previousId ||
            ($row['linkedid'] ?? '') !== $rootA ||
            $uid === '' ||
            $time === '') {
            return $review('cel_identity_or_order_conflict');
        }

        $previousId = $id;

        if ($type === 'LINKEDID_END') {
            $linkedEndCount++;
            $linkedEndTime = $time;
            continue;
        }

        // Any SIP operator channel blocks automatic recovery.
        // Unknown non-trunk SIP channels are also ambiguous.
        if (strpos($name, 'SIP/') === 0 &&
            strpos($name, 'SIP/smg1-') !== 0) {
            return $review('non_client_sip_channel_present');
        }

        if ($type === 'BRIDGE_ENTER' && $uid === $rootA) {
            return $review('operator_side_bridge_present');
        }

        if ($type === 'BRIDGE_ENTER' && $uid === $rootB) {
            $clientBridge = true;
        }

        if (!isset($channels[$uid])) {
            $channels[$uid] = [
                'start' => 0,
                'hangup' => 0,
                'end' => 0,
                'name' => $name
            ];
        }

        if ($type === 'CHAN_START') {
            $channels[$uid]['start']++;
        } elseif ($type === 'HANGUP') {
            $channels[$uid]['hangup']++;
        } elseif ($type === 'CHAN_END') {
            $channels[$uid]['end']++;

            if ($lastEnd === null || $time > $lastEnd) {
                $lastEnd = $time;
            }
        } elseif ($type === 'ANSWER') {
            $answered[$uid] = true;

            if (strpos($name, 'SIP/smg1-') === 0) {
                $trunkAnswered = true;
            }
        }

        if (strpos($name, 'SIP/smg1-') === 0) {
            $trunkFound = true;
        }
    }

    if ($linkedEndCount !== 1 ||
        $linkedEndTime === null ||
        $lastEnd === null ||
        $linkedEndTime < $lastEnd) {
        return $review('terminal_evidence_incomplete');
    }

    if (!isset($channels[$rootA], $channels[$rootB]) ||
        count($channels) !== 3 ||
        !$trunkFound ||
        !$trunkAnswered ||
        !isset($answered[$rootA], $answered[$rootB]) ||
        !$clientBridge) {
        return $review('expected_call_structure_missing');
    }

    foreach ($channels as $channel) {
        if ($channel['start'] !== 1 ||
            $channel['hangup'] !== 1 ||
            $channel['end'] !== 1) {
            return $review('channel_lifecycle_incomplete');
        }
    }

    return [
        'classification' => 'EVIDENCE_AGENT_NO_ANSWER',
        'reason' => 'complete_client_only_call',
        'ended_at' => $linkedEndTime,
        'channels_verified' => count($channels)
    ];
}
