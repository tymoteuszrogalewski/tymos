<?php // GET cam=<kam> t=<epoch> — klatka podgladu najblizsza chwili t (pelna, jesli jest w 12 s), z RAM albo z archiwum.
require_once __DIR__ . '/../inc/rec.inc.php';
$cam = $_GET['cam'] ?? ''; $t = (int)($_GET['t'] ?? 0);
if (!isset(REC_CAMS[$cam]) || $t <= 0) { http_response_code(400); exit; }
$fr = rec_frame_at(rec_frames($cam), $t);
if (!$fr) { http_response_code(404); exit; }
[$name, $remote] = $fr;
header_remove('Pragma');
header('Cache-Control: private, max-age=3600');
header('Content-Type: image/jpeg');
if (!$remote) { $p = REC_ROOT . "/prev/$cam/$name"; header('Content-Length: ' . filesize($p)); readfile($p); exit; }
$in = @fopen(REC_ARCHIVE_URL . "/prev/$cam/$name", 'rb', false, stream_context_create(['http' => ['timeout' => 10]]));
if (!$in) { http_response_code(404); exit; }
fpassthru($in); fclose($in);
