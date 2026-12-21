#!/bin/bash
# DIALUP_CONTROLLED_CUTOVER_V03_V01
# Explicit --apply required.
# Does not activate FTP queue sources or deletion settings.

set -euo pipefail

if [ "${1:-}" != "--apply" ] || [ "$#" -ne 1 ] ||
   [ "$(id -u)" -ne 0 ]; then
    echo "USAGE: root cutover_v03_v01.sh --apply"
    exit 2
fi

PKG="/root/dialup_ftp_sources_v01/v03/cutover_package_v01"
LOCK="/var/lib/asterisk/dialup-importer.lock"
V02_GATE="/etc/dialup/enable-importer-v02"
V03_GATE="/etc/dialup/enable-importer-v03"
V02_CRON="/etc/cron.d/dialup-importer-v02"
V03_CRON="/etc/cron.d/dialup-importer-v03"
REC_CRON="/etc/cron.d/dialup-recovery-v03"
GATE_BACKUP="$PKG/enable-importer-v02.rollback"

DONE=0
CHANGES_STARTED=0
LOCK_HELD=0

rollback() {
    RC=$?
    trap - EXIT

    if [ "$DONE" -eq 1 ]; then
        exit 0
    fi

    if [ "$CHANGES_STARTED" -ne 1 ]; then
        echo "CUTOVER_ABORTED_BEFORE_CHANGES"
        exit "$RC"
    fi

    echo "CUTOVER_FAILED: STARTING_ROLLBACK"

    # Stop new V03 launches BEFORE waiting for the shared lock.
    # An already-running importer must finish or release the lock.
    if ! rm -f "$V03_CRON" "$REC_CRON" "$V03_GATE"; then
        echo "CRITICAL: V03_DISABLE_FAILED"
        echo "MANUAL_INTERVENTION_REQUIRED"
        exit 93
    fi

    echo "PASS: V03_DISABLED_BEFORE_ROLLBACK_LOCK"

    if [ "$LOCK_HELD" -ne 1 ]; then
        if flock -w 30 9; then
            LOCK_HELD=1
        else
            echo "CRITICAL: ROLLBACK_LOCK_UNAVAILABLE"
            echo "V03_GATES_DISABLED_V02_NOT_YET_RESTORED"
            echo "MANUAL_INTERVENTION_REQUIRED"
            exit 90
        fi
    fi

    if [ -f "$GATE_BACKUP" ]; then
        mv -f "$GATE_BACKUP" "$V02_GATE"
    fi

    if [ ! -f "$V02_GATE" ]; then
        echo "CRITICAL: V02_GATE_NOT_RESTORED"
        exit 91
    fi

    cp -p "$PKG/dialup-importer-v02.backup" "$V02_CRON"

    if [ -f "$V02_GATE" ] &&
       [ -f "$V02_CRON" ] &&
       [ ! -e "$V03_GATE" ] &&
       [ ! -e "$V03_CRON" ] &&
       [ ! -e "$REC_CRON" ]; then
        echo "ROLLBACK_COMPLETE: V02_RESTORED"
        exit "$RC"
    fi

    echo "CRITICAL: ROLLBACK_INCOMPLETE"
    exit 92
}

trap rollback EXIT

echo "=== CONTROLLED V03 CUTOVER ==="

test -f "$V02_GATE"
test ! -e "$V03_GATE"
test -f "$V02_CRON"
test ! -e "$V03_CRON"
test ! -e "$REC_CRON"
test ! -e "$GATE_BACKUP"

cmp -s "$V02_CRON" "$PKG/dialup-importer-v02.backup"

test -f "$PKG/dialup-importer-v03.cron"
test -f "$PKG/dialup-recovery-v03.cron"

php -l /opt/dialup/importer_v03_guarded_v07.php
php -l /opt/dialup/recovery_runner_v01.php

# Hold the same lock used by V02, V03 and FTP Recovery.
exec 9>"$LOCK"

if ! flock -n 9; then
    echo "CUTOVER_BLOCKED: IMPORTER_BUSY"
    exit 3
fi

LOCK_HELD=1
echo "PASS: EXCLUSIVE_LOCK_ACQUIRED"

# Abort if FTP sources were enabled since preflight.
SOURCE_STATUS=$(/usr/bin/php <<'PHP'
<?php
require_once '/etc/freepbx.conf';

try {
    $db = new PDO(
        'mysql:host=localhost;dbname=asterisk;charset=utf8mb4',
        $amp_conf['AMPDBUSER'],
        $amp_conf['AMPDBPASS'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $active = (int)$db->query(
        "SELECT COUNT(*) FROM dialup_queue_sources
         WHERE enabled = 1"
    )->fetchColumn();

    echo $active === 0 ? 'SAFE' : 'ACTIVE_SOURCES';

} catch (Throwable $e) {
    echo 'DB_ERROR';
}
PHP
)

if [ "$SOURCE_STATUS" != "SAFE" ]; then
    echo "CUTOVER_BLOCKED: SOURCE_STATE=$SOURCE_STATUS"
    exit 4
fi

echo "PASS: ALL_FTP_SOURCES_DISABLED"

# Disable V02 scheduling before changing activation gates.
CHANGES_STARTED=1

rm -f "$V02_CRON"
echo "PASS: V02_CRON_DISABLED"

install -o root -g root -m 644 \
    "$PKG/dialup-importer-v03.cron" "$V03_CRON"

install -o root -g root -m 644 \
    "$PKG/dialup-recovery-v03.cron" "$REC_CRON"

echo "PASS: V03_CRON_INSTALLED"

# V03 cron entries remain blocked while V02 gate exists.
mv "$V02_GATE" "$GATE_BACKUP"

printf 'ENABLED\n' > "$PKG/v03-gate.tmp"
install -o root -g root -m 644 \
    "$PKG/v03-gate.tmp" "$V03_GATE"
rm -f "$PKG/v03-gate.tmp"

echo "PASS: V03_GATE_ENABLED"

test ! -e "$V02_GATE"
test ! -e "$V02_CRON"
test -f "$V03_GATE"
test -f "$V03_CRON"
test -f "$REC_CRON"

echo "PASS: CUTOVER_STATE_VERIFIED"

# Release lock before running the V03 importer dry-run.
flock -u 9
LOCK_HELD=0

echo "=== V03 POST-CUTOVER VALIDATION ==="

su -s /bin/sh asterisk -c \
'/usr/bin/php /opt/dialup/importer_v03_guarded_v07.php --dry-run'

echo "PASS: V03_DRY_RUN"

# FTP Recovery must have no active sources to process.
su -s /bin/sh asterisk -c \
'/usr/bin/php /opt/dialup/recovery_runner_v01.php --scan'

echo "PASS: FTP_RECOVERY_SCAN"

test ! -e "$V02_GATE"
test -f "$V03_GATE"
test ! -e "$V02_CRON"
test -f "$V03_CRON"
test -f "$REC_CRON"

DONE=1
echo "CUTOVER_COMPLETE: V03_ACTIVE"
echo "FTP_SOURCE_SETTINGS: UNCHANGED"
echo "STALE_CALL_RECOVERY: UNCHANGED"
