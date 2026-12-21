#!/bin/bash
set -euo pipefail

echo "=== RECOVERY CLEARANCE V01 - READ ONLY ==="
echo "MANUAL_CLEARANCE_AUTHORIZED: NO"

DIR=/opt/dialup
INSPECT="$DIR/priority_cycle_recovery_inspector_v01_staged.php"
JOURNAL=/opt/dialup/priority_cycle_v23_state_staged.json

if ! printf '%s\n' \
'aacd2140925b708c2d79e5d6b303fc19509add99ba528089fed243e518c13fee  /opt/dialup/priority_orchestrator_v24_staged.php' \
'85fa597885f50938035584603983138632e1870f0957716154825624cab8dc1c  /opt/dialup/priority_watchdog_v03_staged.sh' \
'6c2528c63d5c3a4dc21fc6ddae4804574de9cc05ada668f7091499b94888f2c8  /opt/dialup/priority_cycle_recovery_inspector_v01_staged.php' |
sha256sum -c -; then
    echo "RECOVERY_ASSESSMENT: DEPENDENCY_MISMATCH"
    exit 2
fi

PRESENT=0
if [ -e "$JOURNAL" ] || [ -L "$JOURNAL" ]; then
    PRESENT=1
fi

echo
echo "=== JOURNAL ==="

INSPECT_RC=0
/usr/bin/timeout -k 2s 12s /usr/bin/php \
    "$INSPECT" "$JOURNAL" || INSPECT_RC=$?

if [ "$PRESENT" -eq 0 ] && [ "$INSPECT_RC" -ne 0 ]; then
    echo "RECOVERY_ASSESSMENT: INSPECTOR_INCONSISTENT"
    exit 2
fi

if [ "$PRESENT" -eq 1 ] && [ "$INSPECT_RC" -ne 2 ]; then
    echo "RECOVERY_ASSESSMENT: INSPECTOR_INCONSISTENT"
    exit 2
fi

echo
echo "=== DATABASE COUNTERS ==="

SQL_OUT=''

if ! SQL_OUT=$(
    /usr/bin/timeout -k 2s 15s /usr/bin/mysql \
        --batch \
        --skip-column-names \
        --connect-timeout=3 \
        --database=asterisk 2>&1 <<'SQL'
SELECT 'CALLS_NONTERMINAL', COUNT(*)
FROM dialup_calls
WHERE status NOT IN ('ended','failed')

UNION ALL
SELECT 'CALLS_TERMINAL_NO_END', COUNT(*)
FROM dialup_calls
WHERE status IN ('ended','failed')
  AND ended_at IS NULL

UNION ALL
SELECT 'PENDING_UNAPPLIED', COUNT(*)
FROM dialup_pending_completions
WHERE applied_at IS NULL

UNION ALL
SELECT 'PENDING_WITHOUT_CALL', COUNT(*)
FROM dialup_pending_completions p
LEFT JOIN dialup_calls c ON c.id=p.call_id
WHERE c.id IS NULL

UNION ALL
SELECT 'OPERATOR_STATE_ROWS', COUNT(*)
FROM dialup_operator_state

UNION ALL
SELECT 'CHANNEL_UNRELEASED', COUNT(*)
FROM dialup_channel_reservations
WHERE state <> 'released'
   OR released_at IS NULL

UNION ALL
SELECT 'JOBS_INFLIGHT', COUNT(*)
FROM dialup_jobs
WHERE status IN ('reserved','calling')

UNION ALL
SELECT 'JOBS_PENDING_NORMAL', COUNT(*)
FROM dialup_jobs
WHERE status='pending'

UNION ALL
SELECT 'CALLS_TOTAL', COUNT(*)
FROM dialup_calls;
SQL
); then
    echo "RECOVERY_ASSESSMENT: DATABASE_READ_FAILED"
    printf '%s\n' "$SQL_OUT" | tail -3
    exit 2
fi

declare -A METRIC=()

while IFS=$'\t' read -r KEY VALUE; do
    if [[ ! "$KEY" =~ ^[A-Z_]+$ ||
          ! "$VALUE" =~ ^[0-9]+$ ]]; then
        echo "RECOVERY_ASSESSMENT: INVALID_DB_RESULT"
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
        echo "RECOVERY_ASSESSMENT: MISSING_$KEY"
        exit 2
    fi

    echo "$KEY=${METRIC[$KEY]}"
done

echo
echo "=== ACTIVE STAGED PROCESSES ==="

ACTIVE=$(
    ps -eo pid=,args= |
    grep -E \
'[p]riority_orchestrator_v[0-9]+_staged.php|[e]ngine_priority_v[0-9]+_staged.php' ||
    true
)

if [ -n "$ACTIVE" ]; then
    echo "$ACTIVE"
else
    echo "ACTIVE_STAGED_PROCESSES: 0"
fi

echo
echo "=== ASTERISK GLOBAL ACTIVITY ==="
echo "NOTE: GLOBAL CHANNEL COUNTS ARE NOT DIALUP-SPECIFIC"

AST_RC=0

/usr/bin/timeout -k 2s 8s \
    /usr/sbin/asterisk -rx \
    "core show channels count" || AST_RC=$?

echo "ASTERISK_READ_EXIT_CODE: $AST_RC"

echo
echo "=== RECOVERY ASSESSMENT ==="

if [ "$PRESENT" -eq 1 ]; then
    echo "RECOVERY_ASSESSMENT: JOURNAL_REQUIRES_RECONCILIATION"
    echo "ACTION: REVIEW_WORKERS_DB_AMI_CDR_CEL"
    echo "AUTO_DELETE: DISABLED"
    exit 2
fi

if [ "$AST_RC" -ne 0 ] || [ -n "$ACTIVE" ]; then
    echo "RECOVERY_ASSESSMENT: PROCESS_OR_ASTERISK_ATTENTION"
    exit 2
fi

CHECK_KEYS=(
    CALLS_NONTERMINAL
    CALLS_TERMINAL_NO_END
    PENDING_UNAPPLIED
    PENDING_WITHOUT_CALL
    OPERATOR_STATE_ROWS
    CHANNEL_UNRELEASED
    JOBS_INFLIGHT
)

for KEY in "${CHECK_KEYS[@]}"; do
    if [ "${METRIC[$KEY]}" -ne 0 ]; then
        echo "RECOVERY_ASSESSMENT: DATABASE_ATTENTION"
        echo "BLOCKING_METRIC: $KEY"
        exit 2
    fi
done

echo "RECOVERY_ASSESSMENT: CLEAR_BASELINE_NO_JOURNAL"
echo "MANUAL_CLEARANCE_AUTHORIZED: NO"
echo "AUTO_DELETE: DISABLED"
exit 0
