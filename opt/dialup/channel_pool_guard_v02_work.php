<?php

// Dial Up channel pool configuration guard.
// PHP 7.4 / MariaDB 5.5.
// Read-only. Does not reserve channels or originate calls.

function dialupGetQueueChannelConfig(PDO $db, int $queueId): array
{
    if ($queueId <= 0) {
        return ['allowed' => false, 'reason' => 'invalid_queue'];
    }

    $stmt = $db->prepare("
        SELECT
            qr.outbound_route_id,
            qr.channel_pool_id,
            qr.max_concurrent_calls,
            qr.routing_enabled,
            cp.max_channels AS pool_max_channels,
            cp.enabled AS pool_enabled
        FROM dialup_queue_routing qr
        LEFT JOIN dialup_channel_pools cp
            ON cp.id = qr.channel_pool_id
        WHERE qr.queue_id = ?
    ");

    $stmt->execute([$queueId]);
    $config = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$config ||
        (int)$config['routing_enabled'] !== 1 ||
        (int)$config['pool_enabled'] !== 1 ||
        (int)$config['max_concurrent_calls'] <= 0 ||
        (int)$config['pool_max_channels'] <= 0) {
        return ['allowed' => false, 'reason' => 'routing_not_configured'];
    }

    $stmt = $db->prepare("
        SELECT COUNT(*)
        FROM outbound_routes
        WHERE route_id = ?
    ");
    $stmt->execute([(int)$config['outbound_route_id']]);

    if ((int)$stmt->fetchColumn() !== 1) {
        return ['allowed' => false, 'reason' => 'route_not_found'];
    }

    // Every trunk of the selected route must belong to this pool.
    $stmt = $db->prepare("
        SELECT
            COUNT(*) AS total_trunks,
            SUM(
                CASE
                    WHEN pt.pool_id = ?
                     AND t.trunkid IS NOT NULL
                     AND t.disabled = 'off'
                     AND LOWER(t.tech) = 'sip'
                     AND t.channelid IS NOT NULL
                     AND t.channelid <> ''
                    THEN 1
                    ELSE 0
                END
            ) AS matching_trunks
        FROM outbound_route_trunks rt
        LEFT JOIN dialup_channel_pool_trunks pt
            ON pt.trunk_id = rt.trunk_id
        LEFT JOIN trunks t
            ON t.trunkid = rt.trunk_id
        WHERE rt.route_id = ?
    ");

    $stmt->execute([
        (int)$config['channel_pool_id'],
        (int)$config['outbound_route_id']
    ]);

    $trunks = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$trunks ||
        (int)$trunks['total_trunks'] === 0 ||
        (int)$trunks['matching_trunks'] !==
            (int)$trunks['total_trunks']) {
        return ['allowed' => false, 'reason' => 'route_pool_mismatch'];
    }

    return [
        'allowed' => true,
        'route_id' => (int)$config['outbound_route_id'],
        'pool_id' => (int)$config['channel_pool_id'],
        'queue_limit' => (int)$config['max_concurrent_calls'],
        'pool_limit' => (int)$config['pool_max_channels']
    ];
}
