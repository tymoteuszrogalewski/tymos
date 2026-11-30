<?php // POST
// ALARM PANIC (2026-11-29): tryb off / disco / alarm (helper panic_mode).
// Samo miganie robi actions/panic_loop.php — odpalamy go od razu (flock pilnuje jednej kopii),
// takze przy "off": jesli petla padla, ta kopia posprzata (flaga + przywrocenie swiatel).
$m = (string)($_POST['mode'] ?? '');
if (!in_array($m, ['off', 'disco', 'alarm'], true)) { echo '{"ok":false}'; exit; }

$prev = ($r = $db->query("SELECT value FROM helpers WHERE name='panic_mode'")) && ($row = $r->fetch_row()) ? $row[0] : 'off';
$ok = $db->query("UPDATE helpers SET value='{$m}' WHERE name='panic_mode'");

exec('setsid nohup php /opt/tymos/actions/panic_loop.php > /dev/null 2>&1 &');

// Telegram tylko przy ALARM (DISCO to pokaz dla znajomych). Kanal alertow, przechodzi przez cisze nocna.
$msg = null;
if ($m === 'alarm' && $prev !== 'alarm') $msg = 'ALARM PANIC WLACZONY — wszystkie swiatla migaja';
if ($m !== 'alarm' && $prev === 'alarm') $msg = 'ALARM PANIC wylaczony';
if ($msg) {
    // W tle: odpowiedz dla kiosku nie czeka na HTTP do Telegrama
    $json = json_encode(['type' => 'text', 'msg' => $msg, 'chat' => 'alert', 'alarm' => true]);
    exec('(echo ' . escapeshellarg($json) . ' | php /opt/tymos/actions/telegram_send.php) > /dev/null 2>&1 &');
}

echo json_encode(['ok' => (bool)$ok, 'value' => $m]);
