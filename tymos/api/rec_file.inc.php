<?php // GET cam=<kam> f=<plik> — segment HD (.ts) albo klatka podgladu (.jpg) z /run/tymosrec.
require_once __DIR__ . '/../inc/rec.inc.php';
$cam = $_GET['cam'] ?? ''; $f = $_GET['f'] ?? '';
if (!isset(REC_CAMS[$cam]) || !preg_match('/^([sf]_)?\d{8}-\d{6}\.(ts|jpg)$/', $f, $m)) { http_response_code(400); exit; }
$path = REC_ROOT . '/' . ($m[2] === 'ts' ? 'hd' : 'prev') . "/$cam/$f";
header_remove('Pragma');
if (!is_file($path)) {
    // Gone from RAM: the remote archive may have it (REC_ARCHIVE_URL).
    // Unreachable archive: answer at once (the player shows its gap card) instead of hanging 15 s.
    $sz = $m[2] === 'ts' && rec_archive_up() ? (rec_remote()[$cam][$f] ?? 0) : 0;
    $in = $sz ? @fopen(REC_ARCHIVE_URL . "/$cam/$f", 'rb', false, stream_context_create(['http' => ['timeout' => 8]])) : false;
    if (!$in) { http_response_code(404); exit; }
    header('Cache-Control: private, max-age=86400');
    header('Content-Type: video/mp2t');
    header('Content-Length: ' . $sz);
    fpassthru($in); fclose($in);
    exit;
}
header('Cache-Control: private, max-age=86400');   // a finished file never changes
header('Content-Type: ' . ($m[2] === 'ts' ? 'video/mp2t' : 'image/jpeg'));
header('Content-Length: ' . filesize($path));
readfile($path);
