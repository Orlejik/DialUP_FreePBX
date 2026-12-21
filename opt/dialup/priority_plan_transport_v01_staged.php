<?php
// DIALUP_PRIORITY_PLAN_TRANSPORT_V01
// PHP 7.4. STAGED. No DB, AMI or Originate.

function dialupValidatePriorityPlan(
    array $plan,
    string $expectedCycle,
    int $expectedWorkers,
    int $globalLimit,
    int $now
): array {
    if (!preg_match('/^[a-f0-9]{32}$/D', $expectedCycle) ||
        $expectedWorkers < 1 ||
        $expectedWorkers > 8 ||
        $globalLimit < 1 ||
        $globalLimit > 100) {
        return ['valid' => false, 'reason' => 'invalid_context'];
    }

    if (($plan['version'] ?? null) !== 1 ||
        ($plan['cycle_id'] ?? null) !== $expectedCycle ||
        !isset($plan['created_at'], $plan['expires_at'],
               $plan['workers'], $plan['global_limit'],
               $plan['assignments']) ||
        !is_int($plan['created_at']) ||
        !is_int($plan['expires_at']) ||
        !is_int($plan['workers']) ||
        !is_int($plan['global_limit']) ||
        !is_array($plan['assignments'])) {
        return ['valid' => false, 'reason' => 'invalid_structure'];
    }

    if ($plan['workers'] !== $expectedWorkers ||
        $plan['global_limit'] !== $globalLimit) {
        return ['valid' => false, 'reason' => 'configuration_mismatch'];
    }

    if ($plan['created_at'] > $now ||
        $plan['expires_at'] <= $now ||
        $plan['expires_at'] <= $plan['created_at'] ||
        $plan['expires_at'] - $plan['created_at'] > 120) {
        return ['valid' => false, 'reason' => 'invalid_lifetime'];
    }

    if (count($plan['assignments']) > $expectedWorkers ||
        count($plan['assignments']) > $globalLimit) {
        return ['valid' => false, 'reason' => 'allocation_exceeded'];
    }

    $seen = [];

    foreach ($plan['assignments'] as $worker => $queue) {
        if (!is_int($worker) ||
            $worker < 0 ||
            $worker >= $expectedWorkers ||
            !is_int($queue) ||
            $queue <= 0 ||
            isset($seen[$worker])) {
            return ['valid' => false, 'reason' => 'invalid_assignment'];
        }

        $seen[$worker] = true;
    }

    return ['valid' => true, 'reason' => 'ok'];
}

function dialupReadPriorityPlan(
    string $path,
    string $cycle,
    int $workers,
    int $limit,
    int $now
): array {
    if (!is_file($path) || is_link($path)) {
        return ['valid' => false, 'reason' => 'missing_plan'];
    }

    $raw = file_get_contents($path);

    if ($raw === false || strlen($raw) > 8192) {
        return ['valid' => false, 'reason' => 'invalid_file'];
    }

    $plan = json_decode($raw, true);

    if (!is_array($plan)) {
        return ['valid' => false, 'reason' => 'invalid_json'];
    }

    $result = dialupValidatePriorityPlan(
        $plan, $cycle, $workers, $limit, $now
    );

    if ($result['valid']) {
        $result['plan'] = $plan;
    }

    return $result;
}