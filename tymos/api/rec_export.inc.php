<?php // GET cam=<kam> from=<epoch> to=<epoch> — fragment nagrania HD jako MP4 do pobrania (bez przekodowania obrazu).
require_once __DIR__ . '/../inc/rec.inc.php';
$cam = $_GET['cam'] ?? ''; $from = (int)($_GET['from'] ?? 0); $to = (int)($_GET['to'] ?? 0);
if (!isset(REC_CAMS[$cam]) || $to <= $from || $to - $from > 1800) { http_response_code(400); echo '{"ok":false}'; exit; }
$parts = []; $tmp = []; $holes = false; $lastEnd = 0;
$out = tempnam('/tmp/tymos', 'rec_') . '.mp4';
foreach (rec_segments($cam) as [$s, $d, $name, $remote]) {
    if ($s + $d <= $from || $s >= $to) continue;
    if ($remote) {   // only in the remote archive: fetch it next to the output first
        $t = substr($out, 0, -4) . "_$name";
        if (!@copy(REC_ARCHIVE_URL . "/$cam/$name", $t, stream_context_create(['http' => ['timeout' => 20]]))) {
            @unlink($t); $holes = true; continue;   // lost on the way: a hole like any other, not a failed export
        }
        $tmp[] = $t; $path = $t;
    } else $path = REC_ROOT . "/hd/$cam/$name";
    if ($lastEnd && $s - $lastEnd > REC_GAP - 10) $holes = true;
    $parts[] = [$s, $d, $path]; $lastEnd = $s + $d;
}
$still = false;
const TIMELAPSE = 20;   // preview-only export: speed-up factor
if (!$parts) {
    // No HD at all: a TIME-LAPSE of the preview frames (one per 10 s), each shown 0.5 s = 20x faster
    // (30 min -> 1.5 min; the camera's own clock is in the picture). Re-encoded at 4 fps, cheap.
    // Mixed ranges stay HD only (no re-encoding of HD).
    $sel = []; $before = null;
    foreach (rec_frames($cam)['s'] as $t => $v) {
        if ($t >= $to) break;
        if ($t <= $from) $before = [$t, $v]; else $sel[] = [$t, $v];
    }
    if ($before && $from - $before[0] <= 15) array_unshift($sel, [$from, $before[1]]);   // frame on screen at `from`
    if (!$sel) { @unlink(substr($out, 0, -4)); http_response_code(404); echo '{"ok":false,"error":"brak nagrania w tym zakresie"}'; exit; }
    foreach ($sel as $i => [$t, [$n, $remote]]) {   // frames from the remote archive: fetch next to the output
        if (!$remote) { $sel[$i][1] = REC_ROOT . "/prev/$cam/$n"; continue; }
        $tf = substr($out, 0, -4) . "_$n";
        if (!@copy(REC_ARCHIVE_URL . "/prev/$cam/$n", $tf, stream_context_create(['http' => ['timeout' => 10]]))) { unset($sel[$i]); continue; }
        $sel[$i][1] = $tmp[] = $tf;
    }
    $sel = array_values($sel);
    if (!$sel) { @unlink(substr($out, 0, -4)); http_response_code(502); echo '{"ok":false,"error":"archiwum zdalne nie odpowiada"}'; exit; }
    $list = substr($out, 0, -4) . '.txt';
    $txt = '';
    foreach ($sel as $i => [$t, $f]) {
        $next = $sel[$i + 1][0] ?? $to;
        $txt .= "file '" . $f . "'\nduration " . round(max(0.25, min(1.0, ($next - max($t, $from)) / TIMELAPSE)), 2) . "\n";
    }
    $txt .= "file '" . $sel[count($sel) - 1][1] . "'\n";   // concat demuxer: last duration needs a closing entry
    file_put_contents($list, $txt);
    $cmd = 'ffmpeg -nostdin -loglevel error -y -f concat -safe 0 -i ' . escapeshellarg($list)
         . ' -vf "fps=4,scale=trunc(iw/2)*2:trunc(ih/2)*2:in_range=full:out_range=tv,format=yuv420p" -color_range tv -c:v libx264 -preset veryfast -tune stillimage -crf 26'
         . ' -movflags +faststart ' . escapeshellarg($out) . ' 2>&1';
    $err = shell_exec($cmd);
    @unlink($list);
    foreach ($tmp as $x) @unlink($x);
    $still = true;
}
if (!$still) {
// Concat DEMUXER (not the concat: protocol): each segment's timestamps are taken relative to its own
// start, so a hole (segments missing: no internet to the archive, recorder restart) is simply skipped
// — the clip jumps in time (the camera clock in the picture shows it) instead of a frozen frame or a
// broken file. Cut points snap to the nearest keyframe (every 2 s), no re-encoding.
$list = substr($out, 0, -4) . '.txt';
$txt = "ffconcat version 1.0\n";
foreach ($parts as $i => [$s, $d, $p]) {
    $txt .= "file '" . $p . "'\n";   // no `duration`: together with `inpoint` it breaks the timestamps (test 16.12)
    if ($s < $from) $txt .= 'inpoint ' . ($from - $s) . "\n";
    if ($s + $d > $to) $txt .= 'outpoint ' . ($to - $s) . "\n";
}
file_put_contents($list, $txt);
$cmd = 'ffmpeg -nostdin -loglevel error -y -f concat -safe 0 -i ' . escapeshellarg($list)
     . ' -map 0 -c copy -movflags +faststart ' . escapeshellarg($out) . ' 2>&1';
$err = shell_exec($cmd);
@unlink($list);
foreach ($tmp as $x) @unlink($x);
}
if (!is_file($out) || filesize($out) < 1000) { @unlink($out); http_response_code(500); echo json_encode(['ok' => false, 'error' => trim((string)$err)]); exit; }
$name = 'TymOS-' . REC_CAMS[$cam] . '-' . date('Y-m-d_H-i-s', $from) . ($still ? '-poklatkowo-x' . TIMELAPSE : '') . ($holes ? '-z-przerwami' : '') . '.mp4';
header_remove('Pragma');
header('Content-Type: video/mp4');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($out));
readfile($out);
@unlink($out);
@unlink(substr($out, 0, -4));   // tempnam() placeholder
