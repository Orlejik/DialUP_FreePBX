#!/bin/bash
set -euo pipefail

if [ "$#" -ne 1 ] || [ "$1" != "--check" ]; then
    echo "PREFLIGHT_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

echo "=== PRODUCTION CLEARANCE PREFLIGHT V01 ==="
echo "MODE: READ_ONLY"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"
echo "DISPATCH_AUTHORIZED: NO"

J=/opt/dialup/priority_cycle_v23_state_staged.json

echo
echo "=== SCHEDULER AND JOURNAL ==="

STATUS=$(
    systemctl show dialup-scheduler.service \
        --property=ActiveState --value 2>/dev/null
) || STATUS=unverified

echo "SCHEDULER_STATE: $STATUS"

if [ -L "$J" ]; then
    echo "JOURNAL_STATUS: UNSAFE_SYMLINK"
elif [ -f "$J" ]; then
    echo "JOURNAL_STATUS: PRESENT"
else
    echo "JOURNAL_STATUS: ABSENT"
fi

echo
echo "=== CUTOVER LOCK METADATA ==="

for lock in \
    /var/run/dialup-scheduler.lock \
    /run/dialup-worker-pool.lock; do

    if [ -L "$lock" ]; then
        echo "UNSAFE_LOCK_SYMLINK: $lock"
    elif [ -f "$lock" ]; then
        stat -c 'LOCK=%n OWNER=%U MODE=%a' "$lock"
    else
        echo "MISSING_LOCK: $lock"
    fi
done

echo "CUTOVER_LOCKS_EXCLUSIVE: NOT_ACQUIRED"

echo
echo "=== READ-ONLY DATABASE COUNTERS ==="

SQL_OUT=$(
    timeout -k 2s 15s /usr/bin/mysql \
        --batch --skip-column-names \
        --connect-timeout=3 \
        --database=asterisk \
        --execute="
SELECT 'CALLS_NONTERMINAL',COUNT(*)
FROM dialup_calls
WHERE status NOT IN ('ended','failed')
UNION ALL
SELECT 'CALLS_TERMINAL_NO_END',COUNT(*)
FROM dialup_calls
WHERE status IN ('ended','failed') AND ended_at IS NULL
UNION ALL
SELECT 'PENDING_UNAPPLIED',COUNT(*)
FROM dialup_pending_completions
WHERE applied_at IS NULL
UNION ALL
SELECT 'PENDING_WITHOUT_CALL',COUNT(*)
FROM dialup_pending_completions p
LEFT JOIN dialup_calls c ON c.id=p.call_id
WHERE c.id IS NULL
UNION ALL
SELECT 'OPERATOR_STATE_ROWS',COUNT(*)
FROM dialup_operator_state
UNION ALL
SELECT 'CHANNEL_UNRELEASED',COUNT(*)
FROM dialup_channel_reservations
WHERE state <> 'released' OR released_at IS NULL
UNION ALL
SELECT 'JOBS_INFLIGHT',COUNT(*)
FROM dialup_jobs
WHERE status IN ('reserved','calling')
UNION ALL
SELECT 'JOBS_PENDING_NORMAL',COUNT(*)
FROM dialup_jobs WHERE status='pending'
UNION ALL
SELECT 'CALLS_TOTAL',COUNT(*)
FROM dialup_calls;
" 2>/dev/null
) || {
    echo "DATABASE_READ: FAILED"
    echo "PREFLIGHT_RESULT: BLOCKED"
    exit 2
}

declare -A METRIC=()

while IFS=$'\t' read -r KEY VALUE; do
    if [[ ! "$KEY" =~ ^[A-Z_]+$ ]] ||
       [[ ! "$VALUE" =~ ^[0-9]+$ ]]; then
        echo "DATABASE_READ: INVALID_RESULT"
        echo "PREFLIGHT_RESULT: BLOCKED"
        exit 2
    fi

    METRIC["$KEY"]="$VALUE"
done <<< "$SQL_OUT"

KEYS=(
    CALLS_NONTERMINAL
    CALLS_TERMINAL_NO_END
    PENDING_UNAPPLIED
    PENDING_WITHOUT_CALL
    OPERATOR_STATE_ROWS
    CHANNEL_UNRELEASED
    JOBS_INFLIGHT
    JOBS_PENDING_NORMAL
    CALLS_TOTAL
)

for KEY in "${KEYS[@]}"; do
    if [ -z "${METRIC[$KEY]+present}" ]; then
        echo "DATABASE_READ: MISSING_$KEY"
        echo "PREFLIGHT_RESULT: BLOCKED"
        exit 2
    fi

    echo "$KEY=${METRIC[$KEY]}"
done

echo "DATABASE_READ: PASS"

echo
echo "=== ACTIVE PRIORITY PROCESSES ==="

ACTIVE=$(
    ps -eo comm=,args= |
    awk '
    $1 == "php" &&
    $0 ~ /\/opt\/dialup\/(priority_orchestrator_v[0-9]+|engine_priority_v[0-9]+)_staged[.]php/ {
        n++
    }
    END { print n+0 }
    '
)

echo "STAGED_PRIORITY_PROCESSES: $ACTIVE"

echo
echo "=== SAFETY DECISION ==="

if [ "$STATUS" != "inactive" ]; then
    echo "BLOCKER: SCHEDULER_NOT_INACTIVE"
fi

if [ ! -f "$J" ] || [ -L "$J" ]; then
    echo "BLOCKER: NO_VALID_RECOVERY_JOURNAL"
fi

if [ "$ACTIVE" -ne 0 ]; then
    echo "BLOCKER: PRIORITY_PROCESSES_ACTIVE"
fi

for KEY in \
    CALLS_NONTERMINAL \
    CALLS_TERMINAL_NO_END \
    PENDING_UNAPPLIED \
    PENDING_WITHOUT_CALL \
    OPERATOR_STATE_ROWS \
    CHANNEL_UNRELEASED \
    JOBS_INFLIGHT; do

    if [ "${METRIC[$KEY]}" -ne 0 ]; then
        echo "BLOCKER: DATABASE_$KEY"
    fi
done

echo "DIALUP_SPECIFIC_AMI_EVIDENCE: NOT_VERIFIED"
echo "BLOCKER: INDEPENDENT_CALL_EVIDENCE_REQUIRED"
echo "MANUAL_RECONCILIATION: REQUIRED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "PREFLIGHT_RESULT: BLOCKED"

exit 2
