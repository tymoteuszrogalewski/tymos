#!/bin/bash
# UniFi Network config backup, pulled over the router API (runs on the Pi).
#
# Credentials come on STDIN as JSON {"username":"...","password":"..."} — never as arguments or
# files on the Pi. The caller (a timer on the admin machine) keeps them in its own secret store.
# The router's self-signed certificate is pinned in /root/.unifi/router.pem (no -k).
#
# Output: /root/backup/unifi/unifi-network-YYYYMMDD-HHMM.unf (root only, holds Wi-Fi keys),
# newest KEEP files kept. Prints the file name on success, exit 1 on any failure.
set -euo pipefail

ROUTER_IP=192.168.1.1
PIN=/root/.unifi/router.pem
DEST=/root/backup/unifi
KEEP=30

umask 077
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

C=(curl -sS --fail --max-time 60 --cacert "$PIN" --connect-to "unifi.local:443:${ROUTER_IP}:443"
   -b "$work/cookie" -c "$work/cookie")
B=https://unifi.local

"${C[@]}" -D "$work/hdr" -o /dev/null -H 'Content-Type: application/json' -d @- "$B/api/auth/login"
csrf=$(grep -i '^x-csrf-token' "$work/hdr" | cut -d' ' -f2 | tr -d '\r')
C+=(-H "X-CSRF-Token: $csrf")

# days=0: settings only (no statistics history) — small and enough to restore the configuration.
url=$("${C[@]}" -H 'Content-Type: application/json' -d '{"cmd":"backup","days":0}' \
        "$B/proxy/network/api/s/default/cmd/backup" | jq -r '.data[0].url // empty')
[ -n "$url" ] || { echo "unifi_backup: router returned no backup url" >&2; exit 1; }

install -d -m700 "$DEST"
out="$DEST/unifi-network-$(date +%Y%m%d-%H%M).unf"
"${C[@]}" -o "$work/backup.unf" "$B/proxy/network$url"
size=$(stat -c %s "$work/backup.unf")
[ "$size" -gt 10000 ] || { echo "unifi_backup: backup too small ($size B)" >&2; exit 1; }
mv "$work/backup.unf" "$out"

"${C[@]}" -o /dev/null -X POST "$B/api/auth/logout" || true

ls -1t "$DEST"/unifi-network-*.unf | tail -n +$((KEEP + 1)) | xargs -r rm -f
echo "$out"
