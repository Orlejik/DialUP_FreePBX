#!/bin/bash
# Dial Up Worker Pool V01
# Not connected to Scheduler.
set -euo pipefail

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

PIDS=()

for ((i=0; i<WORKERS; i++)); do
    (
        echo "$(date '+%F %T') Worker $i started" >> "$LOG"
        # DIALUP_WORKER_SAFE_COMPLETION_V02
        # Never forcibly terminate a Worker during Originate.
        /usr/bin/php /opt/dialup/engine_v04_work.php \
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
