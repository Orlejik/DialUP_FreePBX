#!/bin/bash
# PRIORITY_PRODUCTION_RECOVERY_CONTRACT_V01_STAGED
# Read-only diagnostic contract.
# Never clears journals, modifies databases or authorizes dispatch.

set -euo pipefail

echo "=== PRODUCTION RECOVERY CONTRACT V01 ==="
echo "MODE: READ_ONLY"
echo "MANUAL_CLEARANCE_AUTHORIZED: NO"
echo "AUTO_DELETE: DISABLED"
echo "CUTOVER_AUTHORIZED: NO"

if [ "$#" -ne 1 ] || [ "$1" != "--check" ]; then
    echo "CONTRACT_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

DIR=/opt/dialup
JOURNAL="$DIR/priority_cycle_v23_state_staged.json"
INSPECT="$DIR/priority_cycle_recovery_inspector_v03_staged.php"
RECON="$DIR/priority_recovery_reconciliation_v02_staged.php"

echo
echo "=== VERIFIED DEPENDENCIES ==="

if ! printf '%s\n' \
'031f8a2c8630de6d75fea2f3a5661406387d0fc20ff59bfb34dd07e57979aae1  /opt/dialup/priority_orchestrator_v26_staged.php' \
'4431e3716e763038836102956ea6c4081a6861ef2b5354e015439c1d50afd5f8  /opt/dialup/priority_cycle_recovery_inspector_v03_staged.php' \
'0a942d71495150137ece5bfedd57340383362a199e30719d9b0e88b6b2b92a04  /opt/dialup/priority_recovery_reconciliation_v02_staged.php' |
sha256sum -c -; then

    echo "CONTRACT_RESULT: DEPENDENCY_MISMATCH"
    exit 2
fi

echo
echo "=== SCHEDULER STATUS ==="

SCHEDULER_OK=0

if systemctl is-active --quiet dialup-scheduler.service; then
    echo "SCHEDULER_STATUS: ACTIVE"
    SCHEDULER_OK=1
else
    echo "SCHEDULER_STATUS: NOT_ACTIVE_OR_UNVERIFIED"
fi

echo
echo "=== JOURNAL STATUS ==="

if [ -L "$JOURNAL" ]; then
    echo "CONTRACT_RESULT: UNSAFE_JOURNAL_SYMLINK"
    exit 2
fi

if [ ! -e "$JOURNAL" ]; then

    INSPECT_RC=0

    INSPECT_OUTPUT=$(
        timeout -k 2s 12s /usr/bin/php \
        "$INSPECT" "$JOURNAL" 2>&1
    ) || INSPECT_RC=$?

    printf '%s\n' "$INSPECT_OUTPUT" |
        grep -E '^RECOVERY_STATUS:|^JOURNAL:' || true

    if [ "$INSPECT_RC" -ne 0 ] ||
       ! printf '%s\n' "$INSPECT_OUTPUT" |
            grep -Fxq 'RECOVERY_STATUS: CLEAR'; then

        echo "CONTRACT_RESULT: INSPECTOR_INCONSISTENT"
        exit 2
    fi

    if [ "$SCHEDULER_OK" -ne 1 ]; then
        echo "CONTRACT_RESULT: SCHEDULER_REQUIRES_ATTENTION"
        exit 2
    fi

    echo "CONTRACT_RESULT: NO_PENDING_RECOVERY_JOURNAL"
    echo "DISPATCH_AUTHORIZED: NO"
    exit 0
fi

if [ ! -f "$JOURNAL" ]; then
    echo "CONTRACT_RESULT: INVALID_JOURNAL_TYPE"
    exit 2
fi

echo "JOURNAL: PRESENT"
echo "RECOVERY_MODE: MANUAL_REVIEW_REQUIRED"

echo
echo "=== INSPECT ORIGINAL RECOVERY JOURNAL ==="

INSPECT_RC=0

INSPECT_OUTPUT=$(
    timeout -k 2s 15s /usr/bin/php \
    "$INSPECT" "$JOURNAL" 2>&1
) || INSPECT_RC=$?

printf '%s\n' "$INSPECT_OUTPUT" |
    grep -E \
    '^RECOVERY_STATUS:|^RECOVERY_ACTION:|^OWNER_PROCESS:|^WORKER:|^AUTO_DELETE:' ||
    true

echo "INSPECTOR_EXIT_CODE: $INSPECT_RC"

echo
echo "=== RECONCILE DATABASE AND CALL EVIDENCE ==="

RECON_RC=0

RECON_OUTPUT=$(
    timeout -k 2s 25s /usr/bin/php \
    "$RECON" "$JOURNAL" 2>&1
) || RECON_RC=$?

printf '%s\n' "$RECON_OUTPUT" |
    grep -E \
    '^RECOVERY_RECONCILIATION:|^PASS:|^ALERT:|^EVIDENCE_REVIEW_REQUIRED:|^AUTO_DELETE:' ||
    true

echo "RECONCILIATION_EXIT_CODE: $RECON_RC"

echo
echo "=== PRODUCTION RECOVERY DECISION ==="

echo "JOURNAL_PRESERVATION: REQUIRED"
echo "DB_AMI_CDR_CEL_REVIEW: REQUIRED"
echo "MANUAL_CLEARANCE_AUTHORIZED: NO"
echo "AUTO_DELETE: DISABLED"
echo "DISPATCH_AUTHORIZED: NO"

if [ "$INSPECT_RC" -ne 2 ] ||
   [ "$RECON_RC" -ne 2 ]; then

    echo "CONTRACT_RESULT: DIAGNOSTIC_EXECUTION_REQUIRES_ATTENTION"
    exit 2
fi

echo "CONTRACT_RESULT: PENDING_MANUAL_RECOVERY"
exit 2
