<?php // GET — os czasu nagran: bloki HD, klatki podgladu i zdarzenia wszystkich kamer.
require_once __DIR__ . '/../inc/rec.inc.php';
$out = ['now' => time(), 'archive' => !defined('REC_ARCHIVE_URL') || !REC_ARCHIVE_URL ? null : rec_archive_up(), 'cams' => []];
foreach (REC_CAMS as $cam => $label) {
    // Preview frames as ranges (a frame covers 10 s; >15 s apart = hole): 3 days of single
    // timestamps would make this answer ~1 MB every 10 s. The picture itself comes from rec_frame.
    $prev = [];
    foreach (rec_frames($cam)['s'] as $t => $v) {
        if ($prev && $t - $prev[count($prev) - 1][1] <= 15) $prev[count($prev) - 1][1] = $t + 10;
        else $prev[] = [$t, $t + 10];
    }
    $segs = rec_segments($cam);
    $out['cams'][$cam] = ['label' => $label, 'blocks' => rec_blocks($segs),
                          'remote' => rec_blocks(array_values(array_filter($segs, fn($x) => $x[3]))),   // drawn in another colour
                          'prev' => $prev,
                          'off' => rec_blocks(rec_segments($cam, true))];   // in the archive, which is unreachable now
}
$ev = [];
$r = $db->query("SELECT ts, src, type FROM rec_events WHERE ts >= " . (time() - 7 * 86400) . " ORDER BY ts");
while ($r && $row = $r->fetch_assoc()) $ev[] = ['ts' => (int)$row['ts'], 'src' => $row['src'], 'type' => $row['type']];
$out['events'] = $ev;
echo json_encode($out);
