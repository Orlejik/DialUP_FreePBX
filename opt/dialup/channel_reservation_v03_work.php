<?php

require_once '/opt/dialup/channel_pool_guard_v02_work.php';

// Must be called inside the existing dialupReserve() transaction.
// Locks pool first, then checks queue and pool capacity.
function dialupReserveChannel(
    PDO $db,
    int $callId,
    int $queueId
): array {
    if (!$db->inTransaction()) {
        throw new RuntimeException(
            'Channel reservation requires an active transaction'
        );
    }

    if ($callId <= 0 || $queueId <= 0) {
        throw new InvalidArgumentException('Invalid call or queue');
    }

    $config = dialupGetQueueChannelConfig($db, $queueId);

    if (!$config['allowed']) {
        return $config;
    }

    $stmt = $db->prepare("
        SELECT id, max_channels, enabled
        FROM dialup_channel_pools
        WHERE id = ?
        FOR UPDATE
    ");
    $stmt->execute([$config['pool_id']]);
    $pool = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$pool ||
        (int)$pool['enabled'] !== 1 ||
        (int)$pool['max_channels'] <= 0) {
        return ['allowed' => false, 'reason' => 'pool_unavailable'];
    }

    // Current locking read: avoids stale REPEATABLE READ snapshot.
    $stmt = $db->prepare("
        SELECT call_id
        FROM dialup_channel_reservations
        WHERE pool_id = ?
          AND state IN ('reserved', 'active')
        FOR UPDATE
    ");
    $stmt->execute([$config['pool_id']]);
    $poolUsed = count($stmt->fetchAll(PDO::FETCH_COLUMN));

    if ($poolUsed >= (int)$pool['max_channels']) {
        return ['allowed' => false, 'reason' => 'pool_capacity_reached'];
    }

    // Queue settings are locked by the parent reservation transaction.
    $stmt = $db->prepare("
        SELECT call_id
        FROM dialup_channel_reservations
        WHERE queue_id = ?
          AND state IN ('reserved', 'active')
        FOR UPDATE
    ");
    $stmt->execute([$queueId]);
    $queueUsed = count($stmt->fetchAll(PDO::FETCH_COLUMN));

    if ($queueUsed >= $config['queue_limit']) {
        return ['allowed' => false, 'reason' => 'queue_capacity_reached'];
    }

    $stmt = $db->prepare("
        INSERT INTO dialup_channel_reservations (
            call_id,
            pool_id,
            queue_id,
            outbound_route_id,
            state,
            reserved_at,
            updated_at
        ) VALUES (
            ?, ?, ?, ?, 'reserved', NOW(), NOW()
        )
    ");

    $stmt->execute([
        $callId,
        $config['pool_id'],
        $queueId,
        $config['route_id']
    ]);

    return [
        'allowed' => true,
        'call_id' => $callId,
        'pool_id' => $config['pool_id'],
        'route_id' => $config['route_id']
    ];
}
