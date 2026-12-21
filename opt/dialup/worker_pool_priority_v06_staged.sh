#!/bin/bash
# Dial Up Worker Pool V01
# Not connected to Scheduler.
set -euo pipefail

# PRIORITY_INTEGRATED_PREVIEW_V01
# Runs separate read-only Engine preview processes.
if [ "${1:-}" = "--preview" ]; then
    umask 077
    CONFIG=$(/usr/bin/mysql -N -B -e "
        SELECT parallel_enabled,max_workers,max_active_calls
        FROM asterisk.dialup_dispatch_settings WHERE id=1
    ")
    read -r ENABLED WORKERS LIMIT <<< "$CONFIG"

    if [ "$ENABLED" != "1" ] ||
       ! [[ "$WORKERS" =~ ^[1-8]$ ]] ||
       ! [[ "$LIMIT" =~ ^[0-9]+$ ]] ||
       [ "$LIMIT" -lt 1 ] || [ "$LIMIT" -gt 100 ]; then
        echo "PREVIEW BLOCKED: Invalid configuration"
        exit 2
    fi

    TMPDIR=$(mktemp -d /run/dialup-priority-preview.XXXXXXXX)
    trap 'rm -rf -- "$TMPDIR"' EXIT

    PLAN="$TMPDIR/plan.json"

    /usr/bin/php /opt/dialup/priority_planner_v07_staged.php > "$PLAN"

    CYCLE=$(/usr/bin/php -r '
        $p=json_decode(file_get_contents($argv[1]),true);
        if (!is_array($p) ||
            !isset($p["cycle_id"]) ||
            !preg_match("/^[a-f0-9]{32}$/D",$p["cycle_id"])) {
            exit(1);
        }
        echo $p["cycle_id"];
    ' "$PLAN")

    echo "=== INTEGRATED PRIORITY PREVIEW ==="
    echo "CYCLE: $CYCLE"
    echo "WORKERS: $WORKERS"

    for ((i=0; i<WORKERS; i++)); do
        /usr/bin/php /opt/dialup/engine_priority_v06_staged.php \
            --priority-preview "$i/$WORKERS" "$CYCLE" "$PLAN"
    done

    echo "AMI: NOT ACCESSED"
    echo "ORIGINATE: DISABLED"
    echo "PRODUCTION: UNCHANGED"
    exit 0
fi

MODE="${1:-}"

if [ "$MODE" != "--dry-run" ] && [ "$MODE" != "--execute" ]; then
    echo "Usage: worker_pool_v01.sh --dry-run|--execute"
    exit 2
fi

CONFIG=$(mysql -N -e "
SELECT parallel_enabled,max_workers,max_active_calls
FROM asterisk.dialup_dispatch_settings
WHERE id=1
")

if [ -z "$CONFIG" ]; then
    echo "ERROR: Dispatch configuration missing"
    exit 1
fi

read -r ENABLED WORKERS GLOBAL_LIMIT <<< "$CONFIG"

if ! [[ "$WORKERS" =~ ^[1-8]$ ]] ||
   ! [[ "$GLOBAL_LIMIT" =~ ^[0-9]+$ ]] ||
   [ "$GLOBAL_LIMIT" -lt 1 ] ||
   [ "$GLOBAL_LIMIT" -gt 100 ]; then
    echo "ERROR: Invalid dispatch limits"
    exit 1
fi

echo "DIAL UP WORKER POOL V01"
echo "Parallel enabled: $ENABLED"
echo "Workers: $WORKERS"
echo "Global active calls limit: $GLOBAL_LIMIT"

if [ "$MODE" = "--dry-run" ]; then
    for ((i=0; i<WORKERS; i++)); do
        echo "Worker $i: Job ID MOD $WORKERS = $i"
    done
    echo "DRY RUN COMPLETE - NO CALLS"
    exit 0
fi

if [ "$ENABLED" != "1" ]; then
    echo "EXECUTION BLOCKED: Parallel dispatch disabled"
    exit 3
fi

LOCK=/run/dialup-worker-pool.lock
LOG=/var/log/dialup-worker-pool.log

exec 9>"$LOCK"

if ! flock -n 9; then
    echo "Another Worker Pool is already running"
    exit 1
fi

# PRIORITY_DISPATCH_V06_STAGED
# Execution intentionally blocked until integration validation.
echo "STAGED SAFETY: Worker execution disabled"
exit 3

PLAN_DIR=$(mktemp -d /run/dialup-priority.XXXXXXXX)
umask 077
trap 'rm -rf -- "$PLAN_DIR"' EXIT

PLAN_FILE="$PLAN_DIR/plan.json"

if ! /usr/bin/php /opt/dialup/priority_planner_v07_staged.php \
    > "$PLAN_FILE"; then
    echo "PRIORITY BLOCKED: Planner failed"
    exit 3
fi

CYCLE=$(/usr/bin/php -r '
$p=json_decode(file_get_contents($argv[1]),true);
if (!is_array($p) ||
    !isset($p["cycle_id"]) ||
    !preg_match("/^[a-f0-9]{32}$/D",$p["cycle_id"])) {
    exit(1);
}
echo $p["cycle_id"];
' "$PLAN_FILE") || exit 3

export DIALUP_PRIORITY_CYCLE="$CYCLE"
export DIALUP_PRIORITY_FILE="$PLAN_FILE"

PIDS=()

for ((i=0; i<WORKERS; i++)); do
    (
        echo "$(date '+%F %T') Worker $i started" >> "$LOG"
        # DIALUP_WORKER_SAFE_COMPLETION_V02
        # Never forcibly terminate a Worker during Originate.
        /usr/bin/php /opt/dialup/engine_priority_v06_staged.php \
            --execute-worker "$i/$WORKERS" >> "$LOG" 2>&1
    ) &
    PIDS+=("$!")
done

FAILED=0

for pid in "${PIDS[@]}"; do
    if ! wait "$pid"; then
        FAILED=$((FAILED + 1))
    fi
done

echo "$(date '+%F %T') Worker Pool completed; failures=$FAILED" >> "$LOG"

[ "$FAILED" -eq 0 ]
