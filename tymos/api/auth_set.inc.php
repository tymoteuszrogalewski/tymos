<?php // POST ADMIN — zatwierdz / zmien / usun urzadzenie, wylacz automatyczne akceptowanie (Admin -> Dostep).
// op=approve|update (id, name, role, alerts), op=delete (id), op=bootstrap_off. Model: inc/auth.inc.php.
$op = (string)($_POST['op'] ?? '');
$id = (int)($_POST['id'] ?? 0);

function auth_fail(string $msg): void { echo json_encode(['ok' => false, 'error' => $msg]); exit; }

/** Approved, permanent admins other than $exceptId — the last one cannot be removed or demoted. */
function auth_other_admins(mysqli $db, int $exceptId): int {
    $r = $db->query("SELECT COUNT(*) FROM auth_devices WHERE status = 'ok' AND role = 'admin'
                      AND expires IS NULL AND id <> " . $exceptId);
    return $r ? (int)$r->fetch_row()[0] : 0;
}

if ($op === 'bootstrap_off') {
    $db->query("REPLACE INTO settings (k, v) VALUES ('auth_bootstrap_until', '0')");
    tymos_auth_log($db, 'INFO', 'Automatyczne akceptowanie nowych urządzeń wyłączone');
    echo '{"ok":true}';
    exit;
}

$r = $db->query("SELECT * FROM auth_devices WHERE id = " . $id);
$dev = $r ? $r->fetch_assoc() : null;
if (!$dev) auth_fail('Nie ma takiego urządzenia');

if ($op === 'approve' || $op === 'update') {
    $name   = trim((string)($_POST['name'] ?? ''));
    $name   = mb_substr($name !== '' ? $name : $dev['name'], 0, 64);
    $role   = (string)($_POST['role'] ?? $dev['role']);
    $alerts = !empty($_POST['alerts']) && $_POST['alerts'] !== '0' ? 1 : 0;
    if (!isset(AUTH_ROLES[$role])) auth_fail('Nieznana rola');
    if ($dev['status'] === 'ok' && $dev['role'] === 'admin' && $role !== 'admin' && auth_other_admins($db, $id) === 0) {
        auth_fail('To ostatni admin — najpierw nadaj rolę admin innemu urządzeniu');
    }
    if ($op === 'approve') {
        $st = $db->prepare("UPDATE auth_devices SET name = ?, role = ?, alerts = ?, status = 'ok', code = NULL,
                                   approved = NOW() WHERE id = ?");
    } else {
        $st = $db->prepare("UPDATE auth_devices SET name = ?, role = ?, alerts = ? WHERE id = ?");
    }
    $st->bind_param('ssii', $name, $role, $alerts, $id);
    $st->execute();
    $st->close();
    tymos_auth_sync_map($db);
    tymos_auth_log($db, 'INFO', ($op === 'approve' ? 'Zatwierdzone' : 'Zmienione') . ": {$name}, rola {$role}"
                              . ($alerts ? ', dźwięki' : '') . " (przez " . (tymos_device()['name'] ?? '?') . ')');
    echo '{"ok":true}';
    exit;
}

if ($op === 'delete') {
    if ($dev['status'] === 'ok' && $dev['role'] === 'admin' && $dev['expires'] === null && auth_other_admins($db, $id) === 0) {
        auth_fail('To ostatni admin — nie można go odłączyć');
    }
    $db->query("DELETE FROM auth_devices WHERE id = " . $id);
    tymos_auth_sync_map($db);
    tymos_auth_log($db, 'INFO', ($dev['status'] === 'pending' ? 'Odrzucona prośba' : 'Odłączone') . ": {$dev['name']}"
                              . " (przez " . (tymos_device()['name'] ?? '?') . ')');
    echo '{"ok":true}';
    exit;
}

auth_fail('Nieznana operacja');
