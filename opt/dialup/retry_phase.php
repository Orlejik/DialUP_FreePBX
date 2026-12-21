<?php

// Dial Up Retry Phase v0.1
// Pure decision logic. No SQL, AMI or database writes.

function dialupRetryPhase(
    int $retryAtEnd,
    int $newDue,
    int $activeNew
): string {
    if ($retryAtEnd !== 1) {
        return 'MIXED_PHASE';
    }

    if ($newDue > 0) {
        return 'NEW_JOBS_REMAIN';
    }

    if ($activeNew > 0) {
        return 'ACTIVE_NEW_CALLS';
    }

    return 'RETRY_PHASE';
}
