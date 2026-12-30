#!/bin/bash
set -euo pipefail
BASE=$(cd "$(dirname "$0")/.." && pwd)
"$BASE/scripts/precheck.sh"
while IFS= read -r -d '' f; do cmp -s "$f" "/opt/dialup/${f#"$BASE/src/runtime/"}" || { echo "Runtime mismatch: $f"; exit 1; }; done < <(find "$BASE/src/runtime" -type f -print0)
for f in "$BASE/src/freepbx/dialup/"*; do cmp -s "$f" "/var/www/html/admin/modules/dialup/${f##*/}" || { echo "Module mismatch: $f"; exit 1; }; done
for u in dialup-scheduler.service dialup-listener.service dialup-live-channels.timer; do systemctl show -p ActiveState -p SubState -p ExecStart "$u"; done
asterisk -rx 'dialplan show from-promo-agent'
asterisk -rx 'dialplan show macro-dialout-trunk-predial-hook'
mysql -t asterisk -e 'SELECT id,parallel_enabled,max_workers,max_active_calls FROM dialup_dispatch_settings; SELECT group_id,enabled FROM dialup_group_settings;'
echo 'PASS: installed runtime matches package; review active dialplan/services above'
