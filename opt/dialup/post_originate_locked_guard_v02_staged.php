<?php
// Dial Up Post-Originate Locked Recheck Guard V01
// Pure validation only. Does not acquire database locks.
// The future Executor must supply records read with FOR UPDATE.
// PHP 7.4 compatible.

require_once '/opt/dialup/post_originate_guard_v02_staged.php';

function dialupAssessPostOriginateLockedRecheck(
    array $initial,
    array $locked,
    array $evidence,
    string $amiState,
    string $databaseNow,
    float $amiSnapshotAgeSeconds
): array {

    $review = function (string $reason): array {
        return [
            'decision' => 'REQUIRES_REVIEW',
            'reasons' => [$reason]
        ];
    };

    if (
        !is_finite($amiSnapshotAgeSeconds) ||
        $amiSnapshotAgeSeconds < 0 ||
        $amiSnapshotAgeSeconds > 5.0
    ) {
        return $review('ami_snapshot_stale');
    }

    // These values identify the exact call attempt.
    // A changed value means another component has intervened.
    $identityFields = [
        'id',
        'job_id',
        'queue_id',
        'extension',
        'reservation_token',
        'action_id',
        'started_at',
        'status',
        'result',
        'ended_at',
        'answered_at',
        'connected_at',
        'updated_at'
    ];

    foreach ($identityFields as $field) {
        if (
            !array_key_exists($field, $initial) ||
            !array_key_exists($field, $locked)
        ) {
            return $review('missing_identity_' . $field);
        }

        $before = $initial[$field];
        $after = $locked[$field];

        if (
            ($before === null) !== ($after === null) ||
            (
                $before !== null &&
                (string)$before !== (string)$after
            )
        ) {
            return $review('changed_' . $field);
        }
    }

    // All business-state checks must be repeated using
    // the values read under database locks.
    $assessment = dialupAssessPostOriginateSafety(
        $locked,
        $evidence,
        $amiState,
        $databaseNow
    );

    if (
        ($assessment['decision'] ?? '') !==
        'EVIDENCE_READY_REQUIRES_LOCKED_RECHECK'
    ) {
        return $assessment;
    }

    return [
        'decision' => 'LOCKED_RECHECK_PASSED',
        'result' => $assessment['result'],
        'ended_at' => $assessment['ended_at'],
        'reasons' => []
    ];
}