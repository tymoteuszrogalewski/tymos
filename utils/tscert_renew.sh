#!/bin/bash
# tscert_renew.sh — odnowienie certyfikatu Let's Encrypt dla TYMOS_HOST_VPN z config.inc.php (vhost Tailscale
# w etc/apache2/tymos.conf). `tailscale cert` sam pilnuje waznosci: gdy cert ma jeszcze >1/3 zycia,
# zwraca ten sam bez odpytywania Let's Encrypt. Gdy stary cert jest jeszcze wazny, a pora odnowic,
# tailscaled oddaje STARY i odnawia w tle — nowy dostajemy dopiero przy nastepnym uruchomieniu.
# Dlatego cron codziennie (przy "raz w miesiacu" cert wygasl 6.12.2026, choc nowy lezal w cache).
# Cron root: 0 4 * * * /opt/tymos/utils/tscert_renew.sh
# Wymaga wlaczonego „HTTPS Certificates" w panelu Tailscale (wlaczone 2026-09-07).
CONF="$(dirname "$0")/../tymos/config.inc.php"
cfg() { sed -n "s/^define('$1', *'\([^']*\)'.*/\1/p" "$CONF"; }
NAME=$(cfg TYMOS_HOST_VPN)
DST=/opt/tymos/etc/apache2/ssl
TMP=$(mktemp -d)
if ! tailscale cert --cert-file "$TMP/c.crt" --key-file "$TMP/c.key" "$NAME" >"$TMP/log" 2>&1; then
    logger -t tscert_renew "BLAD tailscale cert: $(tail -1 "$TMP/log")"
    rm -rf "$TMP"; exit 1
fi
if ! cmp -s "$TMP/c.crt" "$DST/tymos-ts.crt"; then
    install -m 644 "$TMP/c.crt" "$DST/tymos-ts.crt"
    install -m 600 "$TMP/c.key" "$DST/tymos-ts.key"
    systemctl reload apache2
    logger -t tscert_renew "cert odnowiony, apache przeladowany ($(openssl x509 -in "$DST/tymos-ts.crt" -noout -enddate))"
fi
rm -rf "$TMP"
# Ostrzezenie, gdy cert uzywany przez Apache wygasa w ciagu 14 dni (cos nie odnawia).
if ! openssl x509 -in "$DST/tymos-ts.crt" -noout -checkend $((14*86400)) >/dev/null; then
    logger -p user.warning -t tscert_renew "UWAGA cert $NAME wygasa <14 dni ($(openssl x509 -in "$DST/tymos-ts.crt" -noout -enddate))"
fi
