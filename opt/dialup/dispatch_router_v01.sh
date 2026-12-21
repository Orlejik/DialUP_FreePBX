#!/bin/bash
# Dial Up Dispatch Router V01
set -euo pipefail

MODE="${1:-}"

if [ "$MODE" != "--execute" ] && [ "$MODE" != "--dry-run" ]; then
    echo "Usage: dispatch_router_v01.sh --execute|--dry-run"
    exit 2
fi

CONFIG=$(/usr/bin/mysql -N -B -e "
    SELECT parallel_enabled, max_workers, max_active_calls
    FROM asterisk.dialup_dispatch_settings
    WHERE id = 1
")

if [ -z "$CONFIG" ]; then
    echo "DISPATCH BLOCKED: configuration unavailable"
    exit 1
fi

read -r ENABLED WORKERS GLOBAL_LIMIT <<< "$CONFIG"

if ! [[ "$ENABLED" =~ ^[01]$ ]] ||
   ! [[ "$WORKERS" =~ ^[1-8]$ ]] ||
   ! [[ "$GLOBAL_LIMIT" =~ ^[0-9]+$ ]] ||
   [ "$GLOBAL_LIMIT" -lt 1 ] ||
   [ "$GLOBAL_LIMIT" -gt 100 ]; then
    echo "DISPATCH BLOCKED: invalid configuration"
    exit 1
fi

if [ "$MODE" = "--dry-run" ]; then
    echo "Parallel enabled: $ENABLED"
    echo "Workers: $WORKERS"
    echo "Global active calls limit: $GLOBAL_LIMIT"

    if [ "$ENABLED" = "1" ]; then
        echo "Selected route: Worker Pool"
    else
        echo "Selected route: Legacy execute-one"
    fi

    echo "DRY RUN COMPLETE - NO CALLS"
    exit 0
fi

if [ "$ENABLED" = "1" ]; then
    exec /opt/dialup/worker_pool_v01.sh --execute
fi

exec /usr/bin/php /opt/dialup/engine_v04_work.php --execute-one
