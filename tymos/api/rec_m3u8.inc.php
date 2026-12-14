<?php // GET cam=<kam> b=<start bloku> — playlista HLS jednego ciaglego bloku HD (Safari odtwarza natywnie).
require_once __DIR__ . '/../inc/rec.inc.php';
$cam = $_GET['cam'] ?? ''; $b = (int)($_GET['b'] ?? 0);
if (!isset(REC_CAMS[$cam])) { http_response_code(400); exit; }
$segs = rec_segments($cam);
$list = []; $on = false; $prevEnd = 0;
foreach ($segs as $sg) {
    if (!$on && $sg[0] >= $b - 1) $on = true;
    if (!$on) continue;
    if ($list && $sg[0] - $prevEnd > REC_GAP - 10) break;   // hole = end of the block
    $list[] = $sg; $prevEnd = $sg[0] + $sg[1];
}
header('Content-Type: application/vnd.apple.mpegurl');
$max = $list ? max(array_column($list, 1)) : 10;
echo "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:" . (int)ceil($max) . "\n#EXT-X-MEDIA-SEQUENCE:0\n#EXT-X-PLAYLIST-TYPE:VOD\n";
foreach ($list as [$s, $d, $name]) {
    echo '#EXT-X-PROGRAM-DATE-TIME:' . date('c', $s) . "\n#EXTINF:" . number_format($d, 3, '.', '') . ",\n";
    echo 'api.php?action=rec_file&cam=' . $cam . '&f=' . $name . "\n";
}
echo "#EXT-X-ENDLIST\n";
