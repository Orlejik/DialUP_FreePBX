#!/bin/bash
set -euo pipefail
BASE=$(cd "$(dirname "$0")/.." && pwd)
[[ $(id -u) == 0 ]] || { echo "Run as root on target FreePBX"; exit 1; }
for c in php mysql fwconsole asterisk systemctl flock openssl sha256sum sudo visudo; do command -v "$c" >/dev/null || { echo "Missing: $c"; exit 1; }; done
[[ -r /etc/freepbx.conf && -d /var/www/html/admin/modules && -d /etc/asterisk ]] || { echo "FreePBX installation missing"; exit 1; }
id asterisk >/dev/null
php -r 'if (PHP_VERSION_ID < 70400 || PHP_VERSION_ID >= 80000) { fwrite(STDERR,"Expected PHP 7.4\n"); exit(1); } foreach (["pdo_mysql","openssl","ftp","posix","mbstring"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"Extension missing: $e\n"); exit(1); }}'
(cd "$BASE" && sha256sum -c MANIFEST.sha256 >/dev/null)
while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done < <(find "$BASE/src" "$BASE/scripts" -name '*.php' -print0)
while IFS= read -r -d '' f; do bash -n "$f"; done < <(find "$BASE" -name '*.sh' -print0)
mysql -NBe 'SELECT VERSION()' asterisk
asterisk -rx 'core show version'
fwconsole --version
echo 'PASS: package integrity, PHP, shell syntax and platform access'
