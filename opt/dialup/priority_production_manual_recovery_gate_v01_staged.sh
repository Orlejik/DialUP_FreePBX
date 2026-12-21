#!/bin/bash
set -euo pipefail
umask 077

if [ "$#" -ne 1 ] || [ "$1" != "--check" ]; then
    echo "RECOVERY_GATE_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

D=/opt/dialup
J="$D/priority_cycle_v23_state_staged.json"
REPORT="$D/priority_production_recovery_report_v03_staged.sh"

echo "=== PRODUCTION MANUAL RECOVERY GATE V01 ==="
echo "MODE: READ_ONLY"
echo "MANUAL_APPROVAL: REQUIRED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"
echo "DISPATCH_AUTHORIZED: NO"

echo
echo "=== COMPONENT INTEGRITY ==="

if ! printf '%s\n' \
'6a722b7a27b7318053e03294ab6d3837309384303901a8b0a53b4cd9d97d08be  /opt/dialup/priority_production_recovery_report_v03_staged.sh' |
sha256sum -c -; then
    echo "RECOVERY_GATE_RESULT: COMPONENT_MISMATCH"
    exit 2
fi

echo
echo "=== JOURNAL ADMISSION ==="

if [ -L "$J" ]; then
    echo "RECOVERY_GATE_RESULT: UNSAFE_JOURNAL_SYMLINK"
    exit 2
fi

if [ ! -e "$J" ]; then
    echo "JOURNAL_STATUS: ABSENT"
    echo "RECOVERY_ACTION: NOT_REQUIRED"
    echo "RECOVERY_GATE_RESULT: NOT_APPLICABLE"
    exit 2
fi

if [ ! -f "$J" ]; then
    echo "RECOVERY_GATE_RESULT: INVALID_JOURNAL_TYPE"
    exit 2
fi

OWNER=$(stat -c '%u' "$J")
MODE=$(stat -c '%a' "$J")
SIZE=$(stat -c '%s' "$J")

echo "JOURNAL_STATUS: PRESENT"
echo "JOURNAL_OWNER_UID: $OWNER"
echo "JOURNAL_MODE: $MODE"
echo "JOURNAL_SIZE: $SIZE"

if [ "$OWNER" != 0 ] ||
   [ $((8#$MODE & 077)) -ne 0 ] ||
   [ "$SIZE" -le 0 ] ||
   [ "$SIZE" -gt 1048576 ]; then
    echo "RECOVERY_GATE_RESULT: UNSAFE_JOURNAL_METADATA"
    exit 2
fi

HASH_BEFORE=$(sha256sum "$J" | awk '{print $1}')

echo
echo "=== SCHEDULER ISOLATION ==="

STATUS=$(
    systemctl show dialup-scheduler.service \
    -p ActiveState -p SubState -p MainPID 2>/dev/null
) || {
    echo "RECOVERY_GATE_RESULT: SYSTEMD_UNAVAILABLE"
    exit 2
}

printf '%s\n' "$STATUS"

ACTIVE=$(printf '%s\n' "$STATUS" |
    sed -n 's/^ActiveState=//p')

SUBSTATE=$(printf '%s\n' "$STATUS" |
    sed -n 's/^SubState=//p')

PID=$(printf '%s\n' "$STATUS" |
    sed -n 's/^MainPID=//p')

if [ "$ACTIVE" != inactive ] ||
   [ "$SUBSTATE" != dead ] ||
   [ "$PID" != 0 ]; then
    echo "BLOCKER: SCHEDULER_NOT_ISOLATED"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "PASS: SCHEDULER INACTIVE"

echo
echo "=== ACTIVE DIALUP PROCESSES ==="

PROCESSES=$(
    ps -eo pid=,args= |
    awk '
    /\/opt\/dialup\/scheduler_v01[.]sh/ ||
    /\/opt\/dialup\/engine_v04_work[.]php/ ||
    /\/opt\/dialup\/engine_priority_v[0-9]+_staged[.]php/ ||
    /\/opt\/dialup\/priority_orchestrator_v[0-9]+_staged[.]php/ ||
    /\/opt\/dialup\/dispatch_router_v01[.]sh/ {
        count++
    }
    END { print count+0 }
    '
)

echo "ACTIVE_DIALUP_PROCESSES: $PROCESSES"

if [ "$PROCESSES" -ne 0 ]; then
    echo "BLOCKER: ACTIVE_DIALUP_PROCESSES"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo
echo "=== KERNEL LOCK INSPECTION ==="

for LOCK in \
    /var/run/dialup-scheduler.lock \
    /run/dialup-worker-pool.lock \
    /run/dialup-priority-orchestrator-staged.lock; do

    if [ -L "$LOCK" ]; then
        echo "BLOCKER: UNSAFE_LOCK_SYMLINK"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi

    if [ ! -f "$LOCK" ]; then
        echo "BLOCKER: LOCK_FILE_MISSING"
        echo "LOCK: $LOCK"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi

    INODE=$(stat -Lc '%i' "$LOCK")

    HOLDERS=$(
        awk -v inode="$INODE" '
        {
            n=split($6,parts,":")
            if (n >= 3 && parts[n] == inode) {
                count++
            }
        }
        END { print count+0 }
        ' /proc/locks
    )

    echo "LOCK=$LOCK HOLDERS=$HOLDERS"

    if [ "$HOLDERS" -ne 0 ]; then
        echo "BLOCKER: KERNEL_LOCK_HELD"
        echo "RECOVERY_GATE_RESULT: BLOCKED"
        exit 2
    fi
done

echo "LOCKS_AVAILABLE_AT_CHECK_TIME: YES"
echo "EXCLUSIVE_RECOVERY_LOCKS_ACQUIRED: NO"

echo
echo "=== UNIFIED RECOVERY EVIDENCE ==="

TMP=$(mktemp /run/dialup-manual-gate-XXXXXX)
trap 'rm -f "$TMP"' EXIT

RC=0

timeout -k 3s 135s \
    bash "$REPORT" --check >"$TMP" 2>&1 || RC=$?

echo "UNIFIED_REPORT_EXIT_CODE: $RC"

grep -E \
'^REPORT_RESULT:|^RECOVERY_STATUS:|^RECOVERY_RECONCILIATION:|^SCHEDULER_ISOLATION:|^DATABASE_READ:|^AMI_CORE_SHOW_CHANNELS:|^CORRELATION_RESULT:|^REPORT_BLOCKER:' \
"$TMP" || true

if [ "$RC" -ne 2 ] ||
   ! grep -Fxq \
       'REPORT_RESULT: PENDING_MANUAL_RECOVERY' "$TMP" ||
   ! grep -Fxq \
       'SCHEDULER_ISOLATION: VERIFIED_INACTIVE' "$TMP" ||
   ! grep -Fxq 'DATABASE_READ: PASS' "$TMP" ||
   ! grep -Fxq 'AMI_CORE_SHOW_CHANNELS: SUCCESS' "$TMP"; then

    echo "BLOCKER: RECOVERY_EVIDENCE_INCOMPLETE"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo
echo "=== JOURNAL INTEGRITY RECHECK ==="

if [ ! -f "$J" ] || [ -L "$J" ] ||
   [ "$(sha256sum "$J" | awk '{print $1}')" != "$HASH_BEFORE" ]; then

    echo "BLOCKER: JOURNAL_CHANGED_DURING_REVIEW"
    echo "RECOVERY_GATE_RESULT: BLOCKED"
    exit 2
fi

echo "PASS: JOURNAL HASH UNCHANGED"

echo
echo "=== MANUAL RECOVERY DECISION ==="

echo "RECOVERY_EVIDENCE: COLLECTED"
echo "UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN"
echo "LOCK_OWNERSHIP_DURING_CLEARANCE: NOT_ESTABLISHED"
echo "OPERATOR_APPROVAL: NOT_OBTAINED"
echo "RECOVERY_GATE_RESULT: MANUAL_REVIEW_REQUIRED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"

exit 2
