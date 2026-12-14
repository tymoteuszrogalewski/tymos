<?php // GET cam=<kam> from=<epoch> to=<epoch> — fragment nagrania HD jako MP4 do pobrania (bez przekodowania obrazu).
require_once __DIR__ . '/../inc/rec.inc.php';
$cam = $_GET['cam'] ?? ''; $from = (int)($_GET['from'] ?? 0); $to = (int)($_GET['to'] ?? 0);
if (!isset(REC_CAMS[$cam]) || $to <= $from || $to - $from > 1800) { http_response_code(400); echo '{"ok":false}'; exit; }
$parts = []; $first = 0;
foreach (rec_segments($cam) as [$s, $d, $name]) {
    if ($s + $d <= $from || $s >= $to) continue;
    if (!$parts) $first = $s;
    $parts[] = REC_ROOT . "/hd/$cam/$name";
}
if (!$parts) { http_response_code(404); echo '{"ok":false,"error":"brak nagrania w tym zakresie"}'; exit; }
$out = tempnam('/tmp/tymos', 'rec_') . '.mp4';
// Cut points snap to the nearest keyframe (every 2 s) — accuracy about 2 s, no re-encoding.
$cmd = 'ffmpeg -nostdin -loglevel error -y -ss ' . max(0, $from - $first) . ' -i ' . escapeshellarg('concat:' . implode('|', $parts))
     . ' -t ' . ($to - $from) . ' -map 0 -c copy -movflags +faststart ' . escapeshellarg($out) . ' 2>&1';
$err = shell_exec($cmd);
if (!is_file($out) || filesize($out) < 1000) { @unlink($out); http_response_code(500); echo json_encode(['ok' => false, 'error' => trim((string)$err)]); exit; }
$name = 'TymOS-' . REC_CAMS[$cam] . '-' . date('Y-m-d_H-i-s', $from) . '.mp4';
header_remove('Pragma');
header('Content-Type: video/mp4');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . filesize($out));
readfile($out);
@unlink($out);
@unlink(substr($out, 0, -4));   // tempnam() placeholder
