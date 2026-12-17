<?php // GET ADMIN — urzadzenia z dostepem + oczekujace prosby (Admin -> Dostep). Model: inc/auth.inc.php.
tymos_auth_sync_map($db);   // also drops expired temporary sessions and stale pending requests
$me   = tymos_device();
$rows = [];
$r = $db->query("SELECT id, name, role, status, code, alerts, ua, ip,
                        UNIX_TIMESTAMP(created) AS created, UNIX_TIMESTAMP(last_seen) AS seen,
                        UNIX_TIMESTAMP(expires) AS expires
                   FROM auth_devices ORDER BY status = 'pending' DESC, expires IS NOT NULL, name, id");
while ($r && $row = $r->fetch_assoc()) {
    foreach (['id', 'alerts', 'created', 'seen', 'expires'] as $k) $row[$k] = $row[$k] === null ? null : (int)$row[$k];
    $row['me'] = $me && (int)$me['id'] === $row['id'];
    $rows[] = $row;
}
echo json_encode(['ok' => true, 'devices' => $rows, 'roles' => AUTH_ROLES,
                  'bootstrap' => max(0, tymos_auth_bootstrap_until($db) - time()), 'now' => time()]);
