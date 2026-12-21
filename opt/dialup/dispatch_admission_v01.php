<?php
// Dial Up Dispatch Admission V01
// PHP 7.4 / MariaDB 5.5.
// Called inside the existing reservation transaction.

function dialupDispatchAcquire(PDO $db): array
{
    if (!$db->inTransaction()) {
        throw new RuntimeException('Dispatch transaction required');
    }

    // Global row lock serializes concurrent reservation admissions.
    // Must be acquired BEFORE locking the Job.
    $stmt = $db->query("
        SELECT parallel_enabled, max_workers, max_active_calls
        FROM dialup_dispatch_settings
        WHERE id = 1
        FOR UPDATE
    ");

    $settings = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$settings) {
        throw new RuntimeException('Dispatch settings missing');
    }

    return $settings;
}

function dialupDispatchCheckLimits(
    PDO $db,
    array $settings,
    int $queueId
): array {
    if (!$db->inTransaction()) {
        throw new RuntimeException('Dispatch transaction required');
    }

    // Preserve legacy behavior until parallel mode is activated.
    if ((int)$settings['parallel_enabled'] !== 1) {
        return ['allowed' => true];
    }

    $globalLimit = (int)$settings['max_active_calls'];

    if ($globalLimit < 1 || $globalLimit > 100) {
        return [
            'allowed' => false,
            'reason' => 'invalid_global_limit'
        ];
    }

    $stmt = $db->prepare("
        SELECT max_active_calls
        FROM dialup_queue_dispatch_settings
        WHERE queue_id = ?
        FOR UPDATE
    ");

    $stmt->execute([$queueId]);
    $queueLimit = $stmt->fetchColumn();

    if ($queueLimit === false ||
        (int)$queueLimit < 1 ||
        (int)$queueLimit > 100) {
        return [
            'allowed' => false,
            'reason' => 'invalid_queue_limit'
        ];
    }

    // Counts include reservations and all unfinished Calls.
    // The global dispatch lock prevents concurrent admissions
    // from exceeding the limits.
    $stmt = $db->prepare("
        SELECT
            COUNT(*) AS global_active,
            COALESCE(
                SUM(CASE WHEN queue_id = ? THEN 1 ELSE 0 END),
                0
            ) AS queue_active
        FROM dialup_calls
        WHERE status NOT IN ('ended', 'failed')
           OR status IS NULL
    ");

    $stmt->execute([$queueId]);
    $counts = $stmt->fetch(PDO::FETCH_ASSOC);

    if ((int)$counts['global_active'] >= $globalLimit) {
        return [
            'allowed' => false,
            'reason' => 'global_concurrency_limit'
        ];
    }

    if ((int)$counts['queue_active'] >= (int)$queueLimit) {
        return [
            'allowed' => false,
            'reason' => 'queue_concurrency_limit'
        ];
    }

    return ['allowed' => true];
}
