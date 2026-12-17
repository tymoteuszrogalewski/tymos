<?php
/**
 * auth.inc.php — devices, roles and pairing (Tailscale-like: a new device shows a code, an admin approves it).
 *
 * MODEL
 *   Every browser (iPad kiosk app, iPhone app, Mac browser) is one DEVICE with a random token in the
 *   HttpOnly cookie `tymos_dev`. The token is the only identity — never the user agent (one iPad =
 *   several identical UAs, a Mac Safari and an iPad app look alike).
 *   Roles:  admin  = everything, incl. the admin panel,
 *           kiosk  = home panel only (no gear, no admin tabs, no ADMIN api endpoints).
 *   Flag `alerts` = this device plays voice announcements, doorbell pulse, washing machine reminder and
 *   shows the "activate sound" circle. Only the kiosk has it; the phone gets Telegram anyway.
 *
 * ENFORCEMENT (two layers, both read the same table)
 *   - PHP: inc/auth_gate.inc.php, prepended to EVERY php request through tymos/.user.ini
 *     (auto_prepend_file) — a new php file in tymos/ is protected without remembering anything.
 *   - Apache: /g2r/ (go2rtc proxy, cameras) and /snap/ (snapshots) never touch PHP; the vhost checks
 *     the cookie against the RewriteMap file AUTH_MAP (token -> role) that tymos_auth_sync_map()
 *     rewrites on every change (etc/apache2/tymos.conf.tpl).
 *   - Requests from the Pi itself (127.0.0.1, ::1 — actions, Telegram photo fetch) are always allowed.
 *
 * PAIRING
 *   Unknown device opening a page -> row status=pending with a 4-digit code -> welcome page with the
 *   code (polls ?tymos_auth=status) + Telegram note. Admin -> Dostep: compare the code, approve with a
 *   name and role. Api requests of unknown devices only get 401 (no pending rows from xhr polling).
 *   BOOTSTRAP: until settings.auth_bootstrap_until (epoch) every unknown device is approved at once,
 *   role guessed from the UA (iPad -> kiosk with alerts, the rest -> admin). Only for the first rollout,
 *   so the existing devices keep working; the guess is shown in Admin -> Dostep and can be changed.
 *
 * TELEGRAM LINK ("Odbierz w TymOS" under the doorbell photo)
 *   Opens in Telegram's own browser = a cookie jar that never paired. The link carries ?k=<ticket>
 *   (HMAC, valid AUTH_TICKET_TTL) that gives a temporary kiosk session without alerts for AUTH_TEMP_TTL.
 *
 * TABLE auth_devices — schema.sql.
 *   Revoking a device = DELETE (the device falls back to the welcome page and can ask again).
 */

const AUTH_COOKIE     = 'tymos_dev';
const AUTH_DIR        = '/opt/tymos/var/auth';        // www-data writable, outside the web root
const AUTH_MAP        = AUTH_DIR . '/devices.map';    // Apache RewriteMap txt: "<token> <role>"
const AUTH_SECRET     = AUTH_DIR . '/secret';         // HMAC key for Telegram link tickets
const AUTH_ROLES      = ['admin' => 'Admin', 'kiosk' => 'Kiosk'];
const AUTH_TICKET_TTL = 900;                          // s — how long a Telegram link opens TymOS
const AUTH_TEMP_TTL   = 1800;                         // s — session given by such a link
const AUTH_PENDING_TTL = 3600;                        // s — unanswered pairing request disappears
const AUTH_PENDING_MAX = 10;                          // pending requests at once (welcome page spam)

/** Request from the Pi itself (actions, scripts, Telegram photo fetch). */
function tymos_auth_is_local(): bool {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return $ip === '127.0.0.1' || $ip === '::1';
}

/** Current device row (array) or null. Set by the gate; null in CLI. */
function tymos_device(): ?array {
    return $GLOBALS['_tymos_device'] ?? null;
}

/** Role check for code that renders UI or serves api. Local requests (no device) count as admin. */
function tymos_can(string $what): bool {
    $d = tymos_device();
    if ($d === null) return PHP_SAPI === 'cli' || tymos_auth_is_local();
    if ($what === 'admin')  return $d['role'] === 'admin';
    if ($what === 'alerts') return (int)$d['alerts'] === 1;
    return false;
}

/** What the UI needs to know about itself (ui.php puts it in window._tymosDev). */
function tymos_device_public(): array {
    $d = tymos_device();
    if ($d === null) return ['id' => 0, 'name' => 'lokalnie', 'role' => 'admin', 'alerts' => false];
    return ['id' => (int)$d['id'], 'name' => $d['name'], 'role' => $d['role'], 'alerts' => (int)$d['alerts'] === 1];
}

function tymos_auth_set_cookie(string $token, int $maxAge): void {
    setcookie(AUTH_COOKIE, $token, [
        'expires'  => time() + $maxAge,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function tymos_auth_cookie(): string {
    $t = (string)($_COOKIE[AUTH_COOKIE] ?? '');
    return preg_match('/^[0-9a-f]{48}$/', $t) ? $t : '';
}

/** Row by token, expired temporary sessions count as absent. */
function tymos_auth_find(mysqli $db, string $token): ?array {
    if ($token === '') return null;
    $st = $db->prepare("SELECT *, UNIX_TIMESTAMP(last_seen) AS seen_t, UNIX_TIMESTAMP(expires) AS exp_t,
                               UNIX_TIMESTAMP(created) AS created_t FROM auth_devices WHERE token = ?");
    $st->bind_param('s', $token);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$row) return null;
    if ($row['exp_t'] !== null && (int)$row['exp_t'] < time()) return null;
    return $row;
}

/** last_seen / ip at most once a minute (the kiosk polls every 3 s). */
function tymos_auth_touch(mysqli $db, array $d): void {
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    if ($d['seen_t'] !== null && time() - (int)$d['seen_t'] < 60 && $d['ip'] === $ip) return;
    $st = $db->prepare("UPDATE auth_devices SET last_seen = NOW(), ip = ? WHERE id = ?");
    $id = (int)$d['id'];
    $st->bind_param('si', $ip, $id);
    $st->execute();
    $st->close();
}

/**
 * Insert a device. Returns [token, id]. $status 'ok' = approved now, 'pending' = gets a pairing code.
 */
function tymos_auth_create(mysqli $db, string $name, string $role, int $alerts, string $status, ?int $ttl = null): array {
    $token = bin2hex(random_bytes(24));
    $code  = $status === 'pending' ? sprintf('%04d', random_int(0, 9999)) : null;
    $ua    = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $ip    = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $exp   = $ttl ? date('Y-m-d H:i:s', time() + $ttl) : null;
    $appr  = $status === 'ok' ? date('Y-m-d H:i:s') : null;
    $st = $db->prepare("INSERT INTO auth_devices (token, name, role, status, code, alerts, ua, ip, approved, last_seen, expires)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)");
    $st->bind_param('sssssissss', $token, $name, $role, $status, $code, $alerts, $ua, $ip, $appr, $exp);
    $st->execute();
    $id = (int)$st->insert_id;
    $st->close();
    if ($status === 'ok') tymos_auth_sync_map($db);
    return [$token, $id];
}

/**
 * Best guess for the bootstrap: name, role, alerts from the UA. Used ONCE, when the device is created —
 * identity is the cookie afterwards. iPadOS sends a desktop "Macintosh" UA; a home screen web app has no
 * "Safari" token at all. The Mac here runs Zen (Firefox), so Macintosh + WebKit without Chrome = iPad.
 */
function tymos_auth_guess(): array {
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (stripos($ua, 'iPad') !== false
        || (stripos($ua, 'Macintosh') !== false && stripos($ua, 'AppleWebKit') !== false
            && stripos($ua, 'Chrome') === false && stripos($ua, 'Firefox') === false)) {
        return ['iPad', 'kiosk', 1];
    }
    if (stripos($ua, 'iPhone') !== false)                                      return ['iPhone', 'admin', 0];
    if (stripos($ua, 'Macintosh') !== false && stripos($ua, 'Firefox') !== false) return ['Mac (Zen)', 'admin', 0];
    if (stripos($ua, 'Macintosh') !== false)                                    return ['Mac', 'admin', 0];
    if (stripos($ua, 'Android') !== false)                                      return ['Android', 'admin', 0];
    return ['Urządzenie', 'admin', 0];
}

function tymos_auth_bootstrap_until(mysqli $db): int {
    $r = $db->query("SELECT v FROM settings WHERE k = 'auth_bootstrap_until'");
    return ($r && $row = $r->fetch_row()) ? (int)$row[0] : 0;
}

/**
 * Rewrite the Apache map (approved, not expired) and drop dead rows. Atomic (rename): Apache re-reads a
 * txt map when its mtime changes and must never see half a file.
 */
function tymos_auth_sync_map(mysqli $db): void {
    $db->query("DELETE FROM auth_devices WHERE (expires IS NOT NULL AND expires < NOW())
                 OR (status = 'pending' AND created < NOW() - INTERVAL " . AUTH_PENDING_TTL . " SECOND)");
    $lines = "# generated by tymos/inc/auth.inc.php — do not edit\n";
    $r = $db->query("SELECT token, role FROM auth_devices WHERE status = 'ok'");
    while ($r && $row = $r->fetch_row()) $lines .= $row[0] . ' ' . $row[1] . "\n";
    if (!is_dir(AUTH_DIR)) @mkdir(AUTH_DIR, 0750, true);
    $tmp = AUTH_MAP . '.tmp' . getmypid();
    if (@file_put_contents($tmp, $lines) !== false) {
        @chmod($tmp, 0640);
        @rename($tmp, AUTH_MAP);
    }
}

// --- Telegram link tickets ---

function tymos_auth_secret(): string {
    $s = @file_get_contents(AUTH_SECRET);
    if ($s !== false && strlen(trim($s)) >= 32) return trim($s);
    if (!is_dir(AUTH_DIR)) @mkdir(AUTH_DIR, 0750, true);
    $s = bin2hex(random_bytes(32));
    @file_put_contents(AUTH_SECRET, $s . "\n");
    @chmod(AUTH_SECRET, 0640);
    if (function_exists('posix_getuid') && posix_getuid() === 0) { @chown(AUTH_SECRET, 'www-data'); @chgrp(AUTH_SECRET, 'www-data'); }
    return $s;
}

/** Ticket for a link (actions/alarm_notify.php): "<expiry>.<hmac>". */
function tymos_auth_ticket(int $ttl = AUTH_TICKET_TTL): string {
    $exp = time() + $ttl;
    return $exp . '.' . substr(hash_hmac('sha256', 'link.' . $exp, tymos_auth_secret()), 0, 32);
}

function tymos_auth_ticket_ok(string $k): bool {
    if (!preg_match('/^(\d{10})\.([0-9a-f]{32})$/', $k, $m)) return false;
    if ((int)$m[1] < time()) return false;
    return hash_equals(substr(hash_hmac('sha256', 'link.' . $m[1], tymos_auth_secret()), 0, 32), $m[2]);
}

/** Fire-and-forget note to the private Telegram chat (same path as api panic_set). */
function tymos_auth_telegram(string $msg): void {
    $json = json_encode(['type' => 'text', 'msg' => $msg]);
    exec('(echo ' . escapeshellarg($json) . ' | php /opt/tymos/actions/telegram_send.php) > /dev/null 2>&1 &');
}

function tymos_auth_log(mysqli $db, string $level, string $msg): void {
    $st = $db->prepare("INSERT INTO log (level, source, message) VALUES (?, 'auth', ?)");
    $st->bind_param('ss', $level, $msg);
    $st->execute();
    $st->close();
}
