#!/bin/sh
# Dial Up Importer V03 timestamp wrapper.
# Does not modify importer logic.

export TZ=Europe/Chisinau

printf '\n=== IMPORT START %s ===\n' \
    "$(date '+%Y-%m-%d %H:%M:%S %Z')"

/usr/bin/php \
    /opt/dialup/importer_v03_guarded_v07.php \
    --import

RC=$?

printf '=== IMPORT END %s EXIT_CODE=%s ===\n' \
    "$(date '+%Y-%m-%d %H:%M:%S %Z')" \
    "$RC"

exit "$RC"
