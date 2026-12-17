<?php
/**
 * auth_gate.inc.php — runs BEFORE every php request in tymos/ (auto_prepend_file in tymos/.user.ini).
 * Lets through: CLI, requests from the Pi itself, approved devices. Everything else gets the welcome page
 * with a pairing code (pages) or 401 (api.php, cnt.php, anything else). Model: inc/auth.inc.php.
 *
 * .user.ini is cached by PHP-FPM (user_ini.cache_ttl, 300 s): a change there takes up to 5 min.
 */
if (PHP_SAPI === 'cli') return;
require_once __DIR__ . '/auth.inc.php';
if (tymos_auth_is_local()) return;
require_once __DIR__ . '/db.inc.php';   // global $db, reused by api.php/cnt.php (require_once)

tymos_auth_gate($db);

function tymos_auth_gate(?mysqli $db): void {
    if ($db === null) {
        // No DB = no way to tell who is asking. The UI retries 503 on its own.
        http_response_code(503);
        exit;
    }
    $token  = tymos_auth_cookie();
    $dev    = tymos_auth_find($db, $token);
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $isPage = in_array($script, ['index.php', 'index2.php', 'ui.php', 'rec.php'], true)
              && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';

    $poll   = ($_GET['tymos_auth'] ?? '') === 'status';   // welcome page asking "approved yet?"

    // First rollout: approve every unknown (or already pending) device at once, role guessed
    // (Admin -> Dostep to fix). Pending too: a device that hit the gate before the bootstrap was set.
    if ((!$dev || $dev['status'] === 'pending') && time() < tymos_auth_bootstrap_until($db)) {
        [$name, $role, $alerts] = tymos_auth_guess();
        if ($dev) {
            $st = $db->prepare("UPDATE auth_devices SET status = 'ok', code = NULL, role = ?, alerts = ?, approved = NOW() WHERE id = ?");
            $id = (int)$dev['id'];
            $st->bind_param('sii', $role, $alerts, $id);
            $st->execute();
            $st->close();
            tymos_auth_sync_map($db);
            $token = $dev['token'];
            tymos_auth_log($db, 'INFO', "Auto-zatwierdzone (start, czekało): {$dev['name']}, rola {$role}, IP " . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        } else {
            // A fresh page fires several requests at once, all without the cookie yet: reuse the device
            // just created for the same browser (IP + UA, last 30 s) instead of one row per request.
            $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
            $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $db->query("SELECT GET_LOCK('tymos_auth_boot', 5)");   // requests of the same millisecond
            $st = $db->prepare("SELECT token FROM auth_devices WHERE status = 'ok' AND expires IS NULL AND ip = ? AND ua = ?
                                   AND created > NOW() - INTERVAL 30 SECOND ORDER BY id LIMIT 1");
            $st->bind_param('ss', $ip, $ua);
            $st->execute();
            $row = $st->get_result()->fetch_row();
            $st->close();
            if ($row) {
                $token = $row[0];
            } else {
                [$token] = tymos_auth_create($db, $name, $role, $alerts, 'ok');
                tymos_auth_log($db, 'INFO', "Auto-zatwierdzone (start): {$name}, rola {$role}" . ($alerts ? ', dźwięki' : '')
                                          . ', IP ' . $ip);
            }
            $db->query("SELECT RELEASE_LOCK('tymos_auth_boot')");
            tymos_auth_set_cookie($token, 10 * 365 * 86400);
        }
        $dev = tymos_auth_find($db, $token);
    }

    if ($poll) {
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode(['status' => $dev ? $dev['status'] : 'none']);
        exit;
    }

    if ($dev && $dev['status'] === 'ok') {
        tymos_auth_touch($db, $dev);
        $GLOBALS['_tymos_device'] = $dev;
        return;
    }

    // Telegram link with a ticket -> temporary kiosk session without alerts.
    $k = (string)($_GET['k'] ?? '');
    if ($k !== '' && tymos_auth_ticket_ok($k)) {
        [$t] = tymos_auth_create($db, 'Link z Telegrama', 'kiosk', 0, 'ok', AUTH_TEMP_TTL);
        tymos_auth_set_cookie($t, AUTH_TEMP_TTL);
        tymos_auth_log($db, 'INFO', 'Link z Telegrama: sesja tymczasowa ' . (AUTH_TEMP_TTL / 60) . ' min, IP ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        $q = $_GET;
        unset($q['k']);
        $path = strtok((string)($_SERVER['REQUEST_URI'] ?? '/'), '?');
        header('Location: ' . $path . ($q ? '?' . http_build_query($q) : ''), true, 302);
        exit;
    }

    if (!$isPage) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo '{"ok":false,"error":"auth"}';
        exit;
    }

    // Page of an unknown device: pairing request (one per device; a deleted one asks again).
    if (!$dev) {
        $r = $db->query("SELECT COUNT(*) FROM auth_devices WHERE status = 'pending'
                          AND created > NOW() - INTERVAL " . AUTH_PENDING_TTL . " SECOND");
        $n = $r ? (int)$r->fetch_row()[0] : 0;
        if ($n >= AUTH_PENDING_MAX) tymos_auth_page(null, 'Za dużo oczekujących próśb o dostęp. Spróbuj za godzinę.');
        [$name] = tymos_auth_guess();
        [$t] = tymos_auth_create($db, $name, 'kiosk', 0, 'pending');
        tymos_auth_set_cookie($t, 10 * 365 * 86400);
        $dev = tymos_auth_find($db, $t);
        tymos_auth_log($db, 'WARN', "Prośba o dostęp: {$name}, kod {$dev['code']}, IP " . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        tymos_auth_telegram("TymOS: nowe urządzenie prosi o dostęp — {$name}, kod {$dev['code']}, IP "
                          . ($_SERVER['REMOTE_ADDR'] ?? '?') . ". Zatwierdzasz w Ustawienia → Dostęp.");
    }
    tymos_auth_page($dev, null);
}

/** Welcome page: the pairing code, polls the status and reloads once approved. Never returns. */
function tymos_auth_page(?array $dev, ?string $err): void {
    http_response_code(401);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    $code = $dev ? htmlspecialchars((string)$dev['code']) : '';
    $name = $dev ? htmlspecialchars((string)$dev['name']) : '';
    $ip   = htmlspecialchars((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    ?><!DOCTYPE html>
<html lang="pl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<link rel="apple-touch-icon" href="apple-touch-icon.png">
<link rel="icon" type="image/svg+xml" href="favicon.svg">
<title>TymOS — dostęp</title>
<style>
  html, body { margin: 0; height: 100%; background: #1a1a1a; color: #e1e1e1;
               font: 16px -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif; }
  .wrap { min-height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center;
          gap: 18px; padding: 24px; box-sizing: border-box; text-align: center; }
  h1 { margin: 0; font-size: 22px; font-weight: 600; color: #9a9a9a; letter-spacing: .5px; }
  .code { font: 700 64px ui-monospace, Menlo, monospace; letter-spacing: 14px; color: #fff;
          background: #232323; border-radius: 16px; padding: 18px 18px 18px 32px; }
  .txt { max-width: 420px; line-height: 1.45; color: #bdbdbd; }
  .dim { font-size: 13px; color: #6f6f6f; }
  .err { color: #ff8a80; }
  button { font: inherit; color: #fff; background: #0288d1; border: 0; border-radius: 10px; padding: 10px 22px; cursor: pointer; }
</style>
</head>
<body>
<div class="wrap">
  <h1>TymOS</h1>
<?php if ($err !== null): ?>
  <div class="txt err"><?= htmlspecialchars($err) ?></div>
<?php else: ?>
  <div class="txt">To urządzenie nie ma jeszcze dostępu.</div>
  <div class="code"><?= $code ?></div>
  <div class="txt" id="msg">Administrator zatwierdza je w <b>Ustawienia → Dostęp</b> — kod musi się zgadzać.
    Strona sama się przeładuje.</div>
  <div class="dim"><?= $name ?> · <?= $ip ?></div>
  <script>
  (function() {
    function poll() {
      fetch('index.php?tymos_auth=status&_=' + Date.now(), {credentials: 'same-origin', cache: 'no-store'})
        .then(function(r) { return r.json(); })
        .then(function(d) {
          if (d.status === 'ok') { location.replace(location.pathname === '/ui.php' ? 'ui.php' : '/'); return; }
          if (d.status === 'none') {
            document.getElementById('msg').innerHTML = 'Prośba wygasła albo została odrzucona.<br><br>'
              + '<button onclick="location.reload()">Poproś ponownie</button>';
            return;
          }
          setTimeout(poll, 3000);
        })
        .catch(function() { setTimeout(poll, 5000); });
    }
    setTimeout(poll, 3000);
  })();
  </script>
<?php endif; ?>
</div>
</body>
</html>
<?php
    exit;
}
