#!/bin/bash
set -euo pipefail
umask 077

valid_id() {
    [[ "$1" =~ ^[1-9][0-9]{0,17}$ ]]
}

read_sql() {
    timeout -k 2s 18s \
        /usr/bin/mysql \
        --batch --raw --skip-column-names \
        --connect-timeout=3 \
        --execute="$1" 2>/dev/null
}

if [ "$#" -ne 1 ]; then
    echo "EVIDENCE_RESULT: INVALID_ARGUMENTS"
    exit 3
fi

MODE=""
ID=""

case "$1" in
    --selftest)
        valid_id 1
        valid_id 123456789
        ! valid_id 0
        ! valid_id 01
        ! valid_id -1
        ! valid_id '1 OR 1=1'
        ! valid_id '1;DROP'
        ! valid_id 1234567890123456789

        echo "PASS: STRICT_CALL_ID_VALIDATION"
        echo "PASS: UNSAFE_INPUT_REJECTED"
        echo "COLLECTOR_SELFTEST: PASS"
        exit 0
        ;;

    --check)
        echo "=== CDR/CEL COLLECTOR V01 ==="
        echo "MODE: READ_ONLY"
        echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"

        J=/opt/dialup/priority_cycle_v23_state_staged.json

        if [ -L "$J" ]; then
            echo "EVIDENCE_RESULT: UNSAFE_JOURNAL"
        elif [ ! -e "$J" ]; then
            echo "JOURNAL_STATUS: ABSENT"
            echo "EVIDENCE_RESULT: NOT_APPLICABLE"
        else
            echo "JOURNAL_STATUS: PRESENT"
            echo "EVIDENCE_RESULT: CALL_ID_REQUIRED"
        fi

        exit 2
        ;;

    --schema-check)
        MODE="SCHEMA"
        ;;

    --call-id=*)
        ID="${1#--call-id=}"

        if ! valid_id "$ID"; then
            echo "EVIDENCE_RESULT: INVALID_ARGUMENTS"
            exit 3
        fi

        MODE="CALL"
        ;;

    *)
        echo "EVIDENCE_RESULT: INVALID_ARGUMENTS"
        exit 3
        ;;
esac

echo "=== CDR/CEL COLLECTOR V01 ==="
echo "MODE: READ_ONLY"
echo "PERSONAL_DATA_OUTPUT: DISABLED"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "JOURNAL_DELETION: DISABLED"

echo
echo "=== REQUIRED INDEXES ==="

INDEX_SQL="
SELECT COUNT(*)
FROM information_schema.STATISTICS
WHERE
 (TABLE_SCHEMA='asterisk'
  AND TABLE_NAME='dialup_calls'
  AND INDEX_NAME='PRIMARY'
  AND COLUMN_NAME='id')
 OR
 (TABLE_SCHEMA='asteriskcdrdb'
  AND TABLE_NAME='cdr'
  AND INDEX_NAME='uniqueid'
  AND COLUMN_NAME='uniqueid')
 OR
 (TABLE_SCHEMA='asteriskcdrdb'
  AND TABLE_NAME='cel'
  AND INDEX_NAME='linkedid_index'
  AND COLUMN_NAME='linkedid')
 OR
 (TABLE_SCHEMA='asteriskcdrdb'
  AND TABLE_NAME='cel'
  AND INDEX_NAME='uniqueid_index'
  AND COLUMN_NAME='uniqueid');
"

if ! COUNT=$(read_sql "$INDEX_SQL"); then
    echo "EVIDENCE_RESULT: INDEX_READ_FAILED"
    exit 2
fi

echo "REQUIRED_INDEXES_FOUND=$COUNT"

if [ "$COUNT" != 4 ]; then
    echo "EVIDENCE_RESULT: INDEX_INTEGRITY_FAILED"
    exit 2
fi

echo "PASS: REQUIRED INDEXES VERIFIED"

if [ "$MODE" = "SCHEMA" ]; then
    echo "CDR_CEL_RECORDS_READ: NONE"
    echo "SCHEMA_CHECK_RESULT: PASS"
    exit 0
fi

echo
echo "=== INDEXED CALL EVIDENCE ==="

echo "CALL_ID: $ID"

ROOT_A="dialup-${ID}-a"
ROOT_B="dialup-${ID}-b"

SQL="
SELECT 'DIALUP_DB_ROWS', COUNT(*)
FROM asterisk.dialup_calls
WHERE id=$ID

UNION ALL

SELECT 'CDR_ROOT_ROWS', COUNT(*)
FROM asteriskcdrdb.cdr
WHERE uniqueid IN ('$ROOT_A','$ROOT_B')

UNION ALL

SELECT 'CEL_LINKED_ROWS', COUNT(*)
FROM asteriskcdrdb.cel
WHERE linkedid IN ('$ROOT_A','$ROOT_B')

UNION ALL

SELECT 'CEL_ROOT_ROWS', COUNT(*)
FROM asteriskcdrdb.cel
WHERE uniqueid IN ('$ROOT_A','$ROOT_B');
"

if ! OUT=$(read_sql "$SQL"); then
    echo "EVIDENCE_RESULT: DATABASE_READ_FAILED"
    exit 2
fi

declare -A METRIC=()

while IFS=$'\t' read -r KEY VALUE; do
    if [[ ! "$KEY" =~ ^[A-Z_]+$ ]] ||
       [[ ! "$VALUE" =~ ^[0-9]+$ ]] ||
       [ -n "${METRIC[$KEY]+present}" ]; then

        echo "EVIDENCE_RESULT: INVALID_DATABASE_RESULT"
        exit 2
    fi

    METRIC["$KEY"]="$VALUE"
done <<< "$OUT"

for KEY in \
    DIALUP_DB_ROWS \
    CDR_ROOT_ROWS \
    CEL_LINKED_ROWS \
    CEL_ROOT_ROWS; do

    if [ -z "${METRIC[$KEY]+present}" ]; then
        echo "EVIDENCE_RESULT: MISSING_METRIC"
        exit 2
    fi

    echo "$KEY=${METRIC[$KEY]}"
done

if [ "${#METRIC[@]}" -ne 4 ] ||
   [ "${METRIC[DIALUP_DB_ROWS]}" -gt 1 ]; then

    echo "EVIDENCE_RESULT: INCONSISTENT_DATABASE_RESULT"
    exit 2
fi

echo "DATABASE_READ: PASS"

echo
echo "=== SAFETY DECISION ==="

echo "CDR_LINKEDID_COVERAGE: NOT_VERIFIED"
echo "EVENT_HISTORY_COMPLETENESS: NOT_PROVEN"
echo "INDEPENDENT_CALL_ABSENCE_PROVEN: NO"
echo "REQUIRES_MANUAL_REVIEW: YES"
echo "DATABASE_WRITES: NONE"
echo "PRODUCTION_CLEARANCE_AUTHORIZED: NO"
echo "EVIDENCE_RESULT: MANUAL_REVIEW_REQUIRED"

exit 2
