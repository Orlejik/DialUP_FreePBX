#!/bin/bash
# DIALUP_UNIFIED_WORKER_POOL_V10_STAGED
# Preview only. No Originate, reservations or DB writes.
set -euo pipefail

echo "=== STEP 268.50.727 ==="
echo "UNIFIED PRIORITY WORKER POOL V10"

if [ "${1:-}" != "--preview" ] || [ "$#" -ne 1 ]; then
    echo "BLOCKED: Only --preview is permitted"
    exit 3
fi

PLANNER=/opt/dialup/priority_planner_v07_staged.php
ENGINE=/opt/dialup/engine_priority_v10_staged.php
TRANSPORT=/opt/dialup/priority_plan_transport_v01_staged.php

check_hash() {
    local actual
    actual=$(sha256sum "$1" | cut -d ' ' -f 1)
    if [ "$actual" != "$2" ]; then
        echo "BLOCKED: Checksum mismatch: $1"
        exit 3
    fi
}

check_hash "$PLANNER" \
    e1ad388b50628ecc683afb01414728cd566fc5fb85411b81f9a3992f5a0d9ea8

check_hash "$ENGINE" \
    a6c3a7af32bdf7da2fb7ccb68f92a202ce90191242fad64b3193cb7dd684e68c

check_hash "$TRANSPORT" \
    aa1e44788162423c9a3a31df4db16cb11387f3143bbfac087f9ae833e561b8c8

echo "PASS: DEPENDENCY CHECKSUMS"

umask 077
WORKDIR=$(mktemp -d /run/dialup-priority-v08.XXXXXXXX)
trap 'rm -rf -- "$WORKDIR"' EXIT

PLAN="$WORKDIR/plan.json"

if ! /usr/bin/php "$PLANNER" > "$PLAN"; then
    echo "BLOCKED: Planner failed"
    exit 3
fi

CONFIG=$(/usr/bin/mysql -N -B -e "
SELECT parallel_enabled,max_workers,max_active_calls
FROM asterisk.dialup_dispatch_settings WHERE id=1
")

read -r ENABLED WORKERS LIMIT <<< "$CONFIG"

if [ "$ENABLED" != "1" ] ||
   ! [[ "$WORKERS" =~ ^[1-8]$ ]] ||
   ! [[ "$LIMIT" =~ ^[0-9]+$ ]] ||
   [ "$LIMIT" -lt 1 ] ||
   [ "$LIMIT" -gt 100 ]; then
    echo "BLOCKED: Invalid dispatch configuration"
    exit 3
fi

if ! CYCLE=$(/usr/bin/php -r '
require_once "/opt/dialup/priority_plan_transport_v01_staged.php";

$p = json_decode(file_get_contents($argv[1]), true);

if (!is_array($p)) {
    exit(2);
}

$cycle = (string)($p["cycle_id"] ?? "");

$r = dialupValidatePriorityPlan(
    $p, $cycle, (int)$argv[2], (int)$argv[3], time()
);

if (!$r["valid"]) {
    fwrite(STDERR, "BLOCKED: ".$r["reason"]."\n");
    exit(2);
}

echo $cycle;
' "$PLAN" "$WORKERS" "$LIMIT"); then
    echo "BLOCKED: Plan validation failed"
    exit 3
fi

echo "PASS: PLAN VALIDATION"
echo "CYCLE: $CYCLE"
echo "WORKERS: $WORKERS"
echo "GLOBAL_LIMIT: $LIMIT"

echo "=== WORKER PREVIEW ==="

FAILED=0

for ((i=0; i<WORKERS; i++)); do
    if ! /usr/bin/php "$ENGINE" \
        --priority-preview "$i/$WORKERS" "$CYCLE" "$PLAN"; then
        echo "FAIL: Worker $i preview"
        FAILED=$((FAILED + 1))
    fi
done

if [ "$FAILED" -ne 0 ]; then
    echo "INTEGRATION: BLOCKED"
    echo "FAILED_WORKERS: $FAILED"
    exit 3
fi

echo "PASS: ALL WORKER PREVIEWS"

echo "=== POST-WAVE DB GATE ==="

# Fail closed on any nonempty plan.
# A Preview is NOT an actual first-wave result.
ASSIGNMENT_COUNT=$(/usr/bin/php -r '
$p=json_decode(file_get_contents($argv[1]),true);
if (!is_array($p) ||
    !isset($p["assignments"]) ||
    !is_array($p["assignments"])) {
    exit(2);
}
echo count($p["assignments"]);
' "$PLAN") || exit 3

echo "PLAN_ASSIGNMENTS: $ASSIGNMENT_COUNT"

if [ "$ASSIGNMENT_COUNT" -ne 0 ]; then
    echo "GATE: BLOCKED"
    echo "REASON: Real Worker results not available in Preview"
    echo "ORIGINATE: NOT EXECUTED"
    exit 3
fi

# Capture the baseline and validate an empty cycle.
BASELINE=$(/usr/bin/mysql -N -B -e "
SELECT COALESCE(MAX(id),0)
FROM asterisk.dialup_calls
") || exit 3

MANIFEST="$WORKDIR/postwave.json"

if ! /usr/bin/php -r '
$p=json_decode(file_get_contents($argv[1]),true);
$b=$argv[2];

if (!is_array($p) ||
    !preg_match("/^[0-9]+$/D",$b) ||
    !empty($p["assignments"])) {
    exit(2);
}

$m=[
    "cycle_id"=>$p["cycle_id"],
    "workers"=>$p["workers"],
    "baseline_id"=>(int)$b,
    "assignments"=>[],
    "worker_results"=>[]
];

echo json_encode($m,JSON_THROW_ON_ERROR);
' "$PLAN" "$BASELINE" > "$MANIFEST"; then
    echo "GATE: BLOCKED"
    exit 3
fi

if ! /usr/bin/php \
    /opt/dialup/priority_postwave_gate_v01_staged.php \
    "$MANIFEST"; then
    echo "GATE: BLOCKED"
    exit 3
fi

echo "PASS: EMPTY-CYCLE DB GATE"
echo "SECOND_WAVE: DISABLED"

echo "RESULT TRACKING: NOT EXECUTED"
echo "SECOND WAVE: NOT EXECUTED"
echo "AMI ORIGINATE: NOT EXECUTED"
echo "DATABASE WRITES: NONE"
echo "PRODUCTION: UNCHANGED"
echo "=== STEP 268.50.727 COMPLETE ==="
