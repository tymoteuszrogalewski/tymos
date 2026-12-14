<?php // GET — os czasu nagran: bloki HD, klatki podgladu i zdarzenia wszystkich kamer.
require_once __DIR__ . '/../inc/rec.inc.php';
$out = ['now' => time(), 'cams' => []];
foreach (REC_CAMS as $cam => $label) {
    $prev = []; $full = [];
    foreach (glob(REC_ROOT . "/prev/$cam/*.jpg") ?: [] as $f) {
        if (@filesize($f) < 1000) continue;
        $b = basename($f);
        if ($b[0] === 's') $prev[] = rec_ts($b); else $full[] = rec_ts($b);
    }
    sort($prev); sort($full);
    $out['cams'][$cam] = ['label' => $label, 'blocks' => rec_blocks(rec_segments($cam)), 'prev' => $prev, 'full' => $full];
}
$ev = [];
$r = $db->query("SELECT ts, src, type FROM rec_events WHERE ts >= " . (time() - 7 * 86400) . " ORDER BY ts");
while ($r && $row = $r->fetch_assoc()) $ev[] = ['ts' => (int)$row['ts'], 'src' => $row['src'], 'type' => $row['type']];
$out['events'] = $ev;
echo json_encode($out);
