<?php
// DIALUP_QUEUE_PERMISSIONS_HELPER_V01
//
// Staged only. No automatic database modifications.
// Explicit user-to-queue permissions.
// Default deny for non-admin users without assignments.

function dialupAclV01AllowedQueues(
    PDO $db,
    $admin,
    string $permission
): array {

    $allowedPermissions = [
        'view_history' => 'can_view_history',
        'manage_jobs' => 'can_manage_jobs',
        'add_number' => 'can_add_number',
        'add_duplicate' => 'can_add_duplicate'
    ];

    if (!isset($allowedPermissions[$permission])) {
        throw new InvalidArgumentException(
            'Unknown Dial Up permission'
        );
    }

    // Existing FreePBX module authorization is mandatory.
    if (
        !is_object($admin) ||
        !method_exists($admin, 'checkSection') ||
        !$admin->checkSection('dialup')
    ) {
        return [];
    }

    if (
        $db->query('SELECT DATABASE()')->fetchColumn()
        !== 'asterisk'
    ) {
        throw new RuntimeException('Unexpected database');
    }

    // Full FreePBX administrators:
    // all queues currently managed by Dial Up.
    if (($admin->checkSection('*') || $admin->checkSection('dialup_admin'))) {

        $stmt = $db->query("
            SELECT queue_id
            FROM dialup_managed_queues
            WHERE is_managed = 1
            ORDER BY queue_id
        ");

        return array_map(
            'intval',
            $stmt->fetchAll(PDO::FETCH_COLUMN)
        );
    }

    // Identity comes from the authenticated FreePBX object.
    $username = $admin->username ?? null;

    if (
        !is_string($username) ||
        $username === '' ||
        strlen($username) > 190
    ) {
        return [];
    }

    $column = $allowedPermissions[$permission];

    // The permission column is selected exclusively
    // from the fixed server-side allowlist above.
    //
    // Join to managed queues prevents access to
    // unmanaged queues through stale ACL assignments.
    $stmt = $db->prepare("
        SELECT mq.queue_id
        FROM dialup_user_queue_permissions p
        INNER JOIN dialup_managed_queues mq
            ON mq.queue_id = p.queue_id
        WHERE p.username = ?
          AND p.`$column` = 1
          AND mq.is_managed = 1
        ORDER BY mq.queue_id
    ");

    $stmt->execute([$username]);

    return array_map(
        'intval',
        $stmt->fetchAll(PDO::FETCH_COLUMN)
    );
}

function dialupAclV01CanAccessQueue(
    PDO $db,
    $admin,
    $queueId,
    string $permission
): bool {

    $queue = (string)$queueId;

    if (
        !ctype_digit($queue) ||
        (int)$queue <= 0
    ) {
        return false;
    }

    $allowed = dialupAclV01AllowedQueues(
        $db,
        $admin,
        $permission
    );

    return in_array((int)$queue, $allowed, true);
}
