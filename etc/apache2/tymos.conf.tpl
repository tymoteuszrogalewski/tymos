# HTTP/2 (mpm_event + php-fpm + mod_http2): one TLS connection per client instead of ~6.
Protocols h2 http/1.1

<VirtualHost *:80>
    ServerName tymos.local
    ServerAlias tymos {{TYMOS_IP_LAN}} {{TYMOS_HOST_VPN}}
    DocumentRoot /opt/tymos/tymos
    RewriteEngine On
    RewriteCond %{HTTPS} off
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]

    ErrorLog /dev/null
    CustomLog /dev/null common
</VirtualHost>

<VirtualHost *:443>
    ServerName tymos.local
    ServerAlias tymos {{TYMOS_IP_LAN}}
    DocumentRoot /opt/tymos/tymos

    SSLEngine on
    SSLCertificateFile /etc/apache2/ssl/tymos.crt
    SSLCertificateKeyFile /etc/apache2/ssl/tymos.key

    <Directory /opt/tymos/tymos>
        AllowOverride All
        Require all granted
    </Directory>

    # DOSTEP (tymos/inc/auth.inc.php): /g2r/ i /snap/ nie przechodza przez PHP, wiec bramka jest tutaj —
    # ciasteczko tymos_dev musi byc w mapie urzadzen (PHP przepisuje ja przy kazdej zmianie, Apache
    # czyta ponownie po zmianie mtime). Zapytania z samego Pi (akcje, zdjecia do Telegrama) przechodza.
    RewriteEngine On
    RewriteMap tymosdev "txt:/opt/tymos/var/auth/devices.map"
    RewriteCond %{REMOTE_ADDR} !^(127\.0\.0\.1|::1)$
    RewriteCond %{HTTP_COOKIE} !(^|;\s*)tymos_dev=[0-9a-f]{48}
    RewriteRule ^/(g2r|snap)/ - [F]
    RewriteCond %{REMOTE_ADDR} !^(127\.0\.0\.1|::1)$
    RewriteCond %{HTTP_COOKIE} (?:^|;\s*)tymos_dev=([0-9a-f]{48})
    RewriteCond ${tymosdev:%1|-} =-
    RewriteRule ^/(g2r|snap)/ - [F]

    # go2rtc proxy — bezposrednio do :1984 bez PHP posrednika (szybszy WHEP handshake)
    ProxyPass /g2r/ http://127.0.0.1:1984/
    ProxyPassReverse /g2r/ http://127.0.0.1:1984/

    # Cached snapshoty kamer w tmpfs (odswiezane co 10s przez system_snapshot_refresh)
    Alias /snap/ /tmp/tymos/
    <Directory /tmp/tymos>
        Require all granted
        # Krotki cache: poster zawsze swiezy przy load/reconnect
        Header set Cache-Control "public, max-age=5"
    </Directory>

    ErrorLog /dev/null
    CustomLog /dev/null common
</VirtualHost>

# VHOST TAILSCALE (2026-09-07): ta sama aplikacja pod nazwa MagicDNS z PRAWDZIWYM certyfikatem
# Let's Encrypt (tailscale cert). Po co: link „Odbierz w TymOS" w powiadomieniu Telegrama musi
# miec nazwe z TLD (Telegram nie linkuje https://tymos/), a wewnetrzna przegladarka Telegrama na iOS
# nie akceptuje samopodpisanego certu -> biala strona. Kiosk i https://tymos zostaja na starym vhoscie.
# Cert i klucz odnawia utils/tscert_renew.sh (cron root, codziennie) — Let's Encrypt wazny 90 dni.
<VirtualHost *:443>
    ServerName {{TYMOS_HOST_VPN}}
    DocumentRoot /opt/tymos/tymos

    SSLEngine on
    SSLCertificateFile /opt/tymos/etc/apache2/ssl/tymos-ts.crt
    SSLCertificateKeyFile /opt/tymos/etc/apache2/ssl/tymos-ts.key

    <Directory /opt/tymos/tymos>
        AllowOverride All
        Require all granted
    </Directory>

    # DOSTEP — jak w vhoscie wyzej
    RewriteEngine On
    RewriteMap tymosdev "txt:/opt/tymos/var/auth/devices.map"
    RewriteCond %{REMOTE_ADDR} !^(127\.0\.0\.1|::1)$
    RewriteCond %{HTTP_COOKIE} !(^|;\s*)tymos_dev=[0-9a-f]{48}
    RewriteRule ^/(g2r|snap)/ - [F]
    RewriteCond %{REMOTE_ADDR} !^(127\.0\.0\.1|::1)$
    RewriteCond %{HTTP_COOKIE} (?:^|;\s*)tymos_dev=([0-9a-f]{48})
    RewriteCond ${tymosdev:%1|-} =-
    RewriteRule ^/(g2r|snap)/ - [F]

    ProxyPass /g2r/ http://127.0.0.1:1984/
    ProxyPassReverse /g2r/ http://127.0.0.1:1984/

    Alias /snap/ /tmp/tymos/
    <Directory /tmp/tymos>
        Require all granted
        Header set Cache-Control "public, max-age=5"
    </Directory>

    ErrorLog /dev/null
    CustomLog /dev/null common
</VirtualHost>
