#!/bin/bash
set -euo pipefail
umask 077

if [ "$#" -ne 1 ] || [ "$1" != "--check" ]; then
    echo "REPORT_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

D=/opt/dialup
J="$D/priority_cycle_v23_state_staged.json"

echo "=== UNIFIED PRODUCTION RECOVERY REPORT V03 ==="
echo "MODE: READ_ONLY"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "DISPATCH_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"

echo
echo "=== DEPENDENCY INTEGRITY ==="

if ! printf '%s\n' \
'6128efc41c68052d0365ce185339b678913ac51fe5d176a895d1ad285aa31b3b  /opt/dialup/priority_production_recovery_contract_v01_staged.sh' \
'80a236d813a1fcbd46b8d7461c65724bdab407ebc60a2dd69fdf3f37103762c4  /opt/dialup/priority_production_clearance_preflight_v01_staged.sh' \
'd6c44bd8e859ec8c1f2f7bf3554c646fa856be654d2ffc1f43e1c1c02b9190e5  /opt/dialup/priority_live_channel_evidence_v01_staged.sh' \
'bbbdb6d324104b9f10900e73549d74d8027d080402bd7d1f9fc9c80b1f2fba33  /opt/dialup/priority_ami_channel_correlation_v01_staged.sh' |
sha256sum -c -; then
    echo "REPORT_RESULT: DEPENDENCY_MISMATCH"
    exit 2
fi

TMP=$(mktemp -d /run/dialup-recovery-report-XXXXXX)
trap 'rm -rf -- "$TMP"' EXIT

echo
echo "=== SCHEDULER ==="

ACTIVE=$(
    systemctl show dialup-scheduler.service \
        -p ActiveState 2>/dev/null |
    sed -n 's/^ActiveState=//p'
) || ACTIVE=unverified

SUBSTATE=$(
    systemctl show dialup-scheduler.service \
        -p SubState 2>/dev/null |
    sed -n 's/^SubState=//p'
) || SUBSTATE=unverified

echo "SCHEDULER_ACTIVE_STATE: ${ACTIVE:-unverified}"
echo "SCHEDULER_SUBSTATE: ${SUBSTATE:-unverified}"

MAINPID=$(
    systemctl show dialup-scheduler.service \
        -p MainPID 2>/dev/null |
    sed -n 's/^MainPID=//p'
) || MAINPID=unverified

echo "SCHEDULER_MAIN_PID: ${MAINPID:-unverified}"

echo
echo "=== RECOVERY JOURNAL ==="

if [ -L "$J" ]; then
    JOURNAL_STATE=UNSAFE_SYMLINK
    ORIGINAL_HASH=none
elif [ -f "$J" ]; then
    JOURNAL_STATE=PRESENT
    ORIGINAL_HASH=$(sha256sum "$J" | awk '{print $1}')
elif [ -e "$J" ]; then
    JOURNAL_STATE=INVALID_TYPE
    ORIGINAL_HASH=none
else
    JOURNAL_STATE=ABSENT
    ORIGINAL_HASH=none
fi

echo "JOURNAL_STATUS: $JOURNAL_STATE"

echo
echo "=== RECOVERY CONTRACT ==="

CONTRACT_RC=0

timeout -k 2s 45s \
    bash "$D/priority_production_recovery_contract_v01_staged.sh" \
    --check >"$TMP/contract.log" 2>&1 || CONTRACT_RC=$?

echo "CONTRACT_EXIT_CODE: $CONTRACT_RC"

grep -E \
'^CONTRACT_RESULT:|^RECOVERY_STATUS:|^RECOVERY_RECONCILIATION:|^JOURNAL_PRESERVATION:' \
"$TMP/contract.log" || true

echo
echo "=== DATABASE CLEARANCE PREFLIGHT ==="

PREFLIGHT_RC=0

timeout -k 2s 35s \
    bash "$D/priority_production_clearance_preflight_v01_staged.sh" \
    --check >"$TMP/preflight.log" 2>&1 || PREFLIGHT_RC=$?

echo "PREFLIGHT_EXIT_CODE: $PREFLIGHT_RC"

grep -E \
'^DATABASE_READ:|^CALLS_NONTERMINAL=|^PENDING_UNAPPLIED=|^CHANNEL_UNRELEASED=|^JOBS_INFLIGHT=|^JOBS_PENDING_NORMAL=|^BLOCKER:|^PREFLIGHT_RESULT:' \
"$TMP/preflight.log" || true

echo
echo "=== ASTERISK CHANNEL EVIDENCE ==="

CHANNEL_RC=0

timeout -k 2s 35s \
    bash "$D/priority_live_channel_evidence_v01_staged.sh" \
    --check >"$TMP/channels.log" 2>&1 || CHANNEL_RC=$?

echo "CHANNEL_EVIDENCE_EXIT_CODE: $CHANNEL_RC"

grep -E \
'^GLOBAL_ACTIVE_CHANNELS=|^CHANNEL_RECORDS=|^EXACT_DIALUP_ID_CHANNELS=|^SUSPICIOUS_DIALUP_CHANNELS=|^PROMO_CONTEXT_CHANNELS=|^MALFORMED_RECORDS=|^EVIDENCE_RESULT:|^CLEARANCE_EVIDENCE:' \
"$TMP/channels.log" || true

echo
echo "=== AMI CHANNEL CORRELATION ==="

AMI_RC=0

timeout -k 2s 40s \
    bash "$D/priority_ami_channel_correlation_v01_staged.sh" \
    --check >"$TMP/ami.log" 2>&1 || AMI_RC=$?

echo "AMI_CORRELATION_EXIT_CODE: $AMI_RC"

grep -E \
'^DATABASE_SNAPSHOT:|^DATABASE_CALL_RECORDS=|^AMI_CORE_SHOW_CHANNELS:|^CHANNEL_EVENTS=|^CHANNELS_WITH_EXACT_DIALUP_IDS=|^CHANNELS_MATCHING_DATABASE=|^CHANNELS_WITH_UNKNOWN_DIALUP_IDS=|^CHANNELS_WITH_TERMINAL_DB_STATUS=|^PROMO_CONTEXT_CHANNELS=|^CORRELATION_RESULT:|^CLEARANCE_EVIDENCE:' \
"$TMP/ami.log" || true

echo
echo "=== JOURNAL INTEGRITY POSTCHECK ==="

if [ "$JOURNAL_STATE" = "ABSENT" ]; then
    if [ -e "$J" ] || [ -L "$J" ]; then
        echo "JOURNAL_INTEGRITY: CHANGED_DURING_CHECK"
        echo "REPORT_RESULT: ATTENTION_REQUIRED"
        exit 2
    fi
    echo "JOURNAL_INTEGRITY: STILL_ABSENT"
elif [ "$JOURNAL_STATE" = "PRESENT" ]; then
    if [ ! -f "$J" ] || [ -L "$J" ]; then
        echo "JOURNAL_INTEGRITY: CHANGED_DURING_CHECK"
        echo "REPORT_RESULT: ATTENTION_REQUIRED"
        exit 2
    fi

    FINAL_HASH=$(sha256sum "$J" | awk '{print $1}')

    if [ "$FINAL_HASH" != "$ORIGINAL_HASH" ]; then
        echo "JOURNAL_INTEGRITY: HASH_CHANGED"
        echo "REPORT_RESULT: ATTENTION_REQUIRED"
        exit 2
    fi

    echo "JOURNAL_INTEGRITY: HASH_UNCHANGED"
else
    echo "JOURNAL_INTEGRITY: UNSAFE_STATE"
    echo "REPORT_RESULT: ATTENTION_REQUIRED"
    exit 2
fi

echo
echo "=== UNIFIED RECOVERY DECISION ==="

echo "MANUAL_CLEARANCE_AUTHORIZED: NO"
echo "DISPATCH_AUTHORIZED: NO"
echo "INDEPENDENT_AMI_CORRELATION: LIVE_CHECK_PERFORMED"
echo "UNTAGGED_CALLS_EXCLUDED: NOT_PROVEN"

if [ "$JOURNAL_STATE" = "ABSENT" ]; then

    if [ "$ACTIVE" != "active" ] ||
       [ "$SUBSTATE" != "running" ] ||
       ! [[ "$MAINPID" =~ ^[1-9][0-9]*$ ]]; then

        echo "REPORT_BLOCKER: SCHEDULER_BASELINE_UNEXPECTED"
        echo "REPORT_RESULT: ATTENTION_REQUIRED"
        exit 2
    fi

    echo "SCHEDULER_ISOLATION: NOT_REQUIRED"

elif [ "$JOURNAL_STATE" = "PRESENT" ]; then

    if [ "$ACTIVE" = "active" ]; then
        echo "REPORT_BLOCKER: SCHEDULER_STILL_ACTIVE_WITH_JOURNAL"
        echo "REPORT_RESULT: ATTENTION_REQUIRED"
        exit 2
    fi

    if [ "$ACTIVE" != "inactive" ] ||
       [ "$SUBSTATE" != "dead" ] ||
       [ "$MAINPID" != "0" ]; then

        echo "REPORT_BLOCKER: SCHEDULER_ISOLATION_UNVERIFIED"
        echo "REPORT_RESULT: ATTENTION_REQUIRED"
        exit 2
    fi

    echo "SCHEDULER_ISOLATION: VERIFIED_INACTIVE"
    echo "NOTE: EXCLUSIVE_RECOVERY_LOCKS_NOT_ACQUIRED"
    echo "NOTE: CHILD_PROCESS_ABSENCE_NOT_PROVEN"

else
    echo "REPORT_BLOCKER: INVALID_JOURNAL_STATE"
    echo "REPORT_RESULT: ATTENTION_REQUIRED"
    exit 2
fi

if [ "$PREFLIGHT_RC" -ne 2 ] ||
   ! grep -Fxq 'PREFLIGHT_RESULT: BLOCKED' \
        "$TMP/preflight.log" ||
   ! grep -Fxq 'DATABASE_READ: PASS' \
        "$TMP/preflight.log"; then

    echo "REPORT_BLOCKER: PREFLIGHT_INCONSISTENT"
    echo "REPORT_RESULT: ATTENTION_REQUIRED"
    exit 2
fi

if [ "$CHANNEL_RC" -ne 2 ] ||
   ! grep -Fxq 'CLEARANCE_EVIDENCE: INSUFFICIENT' \
        "$TMP/channels.log"; then

    echo "REPORT_BLOCKER: CHANNEL_EVIDENCE_INCONSISTENT"
    echo "REPORT_RESULT: ATTENTION_REQUIRED"
    exit 2
fi

if [ "$AMI_RC" -ne 2 ] ||
   ! grep -Fxq 'DATABASE_SNAPSHOT: VALID' "$TMP/ami.log" ||
   ! grep -Fxq 'AMI_CORE_SHOW_CHANNELS: SUCCESS' "$TMP/ami.log" ||
   ! grep -Fxq 'CLEARANCE_EVIDENCE: INSUFFICIENT' "$TMP/ami.log"; then

    echo "REPORT_BLOCKER: AMI_CORRELATION_UNAVAILABLE"
    echo "REPORT_RESULT: ATTENTION_REQUIRED"
    exit 2
fi

if ! grep -Fxq \
    'CORRELATION_RESULT: NO_TAGGED_CHANNELS_OBSERVED' \
    "$TMP/ami.log"; then

    echo "REPORT_BLOCKER: DIALUP_ACTIVE_OR_UNVERIFIED_AMI_CHANNELS"
    echo "REPORT_RESULT: ATTENTION_REQUIRED"
    exit 2
fi

if [ "$JOURNAL_STATE" = "ABSENT" ] &&
   [ "$CONTRACT_RC" -eq 0 ] &&
   grep -Fxq \
       'CONTRACT_RESULT: NO_PENDING_RECOVERY_JOURNAL' \
       "$TMP/contract.log"; then

    echo "RECOVERY_ACTION: NOT_REQUIRED"
    echo "CLEARANCE_STATUS: NOT_AUTHORIZED"
    echo "REPORT_RESULT: NO_PENDING_RECOVERY_JOURNAL"
    exit 0
fi

if [ "$JOURNAL_STATE" = "PRESENT" ] &&
   [ "$CONTRACT_RC" -eq 2 ] &&
   grep -Fxq \
       'CONTRACT_RESULT: PENDING_MANUAL_RECOVERY' \
       "$TMP/contract.log"; then

    echo "RECOVERY_ACTION: MANUAL_INVESTIGATION_REQUIRED"
    echo "CLEARANCE_STATUS: NOT_AUTHORIZED"
    echo "REPORT_RESULT: PENDING_MANUAL_RECOVERY"
    exit 2
fi

echo "REPORT_BLOCKER: RECOVERY_COMPONENTS_INCONSISTENT"
echo "REPORT_RESULT: ATTENTION_REQUIRED"
exit 2
