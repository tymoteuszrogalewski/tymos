<?php // POST t=<ring stamp> — the ring was answered on SOME device (kiosk, phone, Mac).
// doorbell_check stops reporting that ring, so the handset stops pulsing everywhere, not only on the
// device that answered (before, the ack lived only in that page's window._dbRingAck).
$t = (int)($_POST['t'] ?? 0);
if ($t <= 0) { echo '{"ok":false}'; exit; }
$db->query("INSERT INTO settings (k, v) VALUES ('doorbell_ring_ack', '{$t}') "
         . "ON DUPLICATE KEY UPDATE v = GREATEST(CAST(v AS UNSIGNED), VALUES(v))");
echo json_encode(['ok' => true, 'ack' => $t]);
