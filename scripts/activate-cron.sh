#!/bin/bash
set -euo pipefail
BASE=$(cd "$(dirname "$0")/.." && pwd)
[[ $(id -u) == 0 && $# == 1 && "$1" == --apply ]] || { echo "Usage: $0 --apply (installs three cron entries; existing gates may enable writes)"; exit 2; }
[[ -s /etc/dialup/ami.ini && -f /etc/dialup/queue_source.key && $(stat -c %s /etc/dialup/queue_source.key) == 32 ]] || { echo 'AMI config or FTP key missing'; exit 1; }
php "$BASE/scripts/ami-probe.php"
for f in "$BASE/config/cron.d/"*; do
    d=/etc/cron.d/${f##*/}
    [[ ! -L "$d" ]] || exit 1
    [[ ! -e "$d" ]] || cmp -s "$f" "$d" || { echo "Existing cron differs: $d; merge manually"; exit 1; }
done
for f in "$BASE/config/cron.d/"*; do
    d=/etc/cron.d/${f##*/}
    [[ -e "$d" ]] || install -o root -g root -m 0644 "$f" "$d"
done
echo 'Cron installed. No gates changed; check their current states.'
