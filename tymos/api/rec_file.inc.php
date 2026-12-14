<?php // GET cam=<kam> f=<plik> — segment HD (.ts) albo klatka podgladu (.jpg) z /run/tymosrec.
require_once __DIR__ . '/../inc/rec.inc.php';
$cam = $_GET['cam'] ?? ''; $f = $_GET['f'] ?? '';
if (!isset(REC_CAMS[$cam]) || !preg_match('/^([sf]_)?\d{8}-\d{6}\.(ts|jpg)$/', $f, $m)) { http_response_code(400); exit; }
$path = REC_ROOT . '/' . ($m[2] === 'ts' ? 'hd' : 'prev') . "/$cam/$f";
if (!is_file($path)) { http_response_code(404); exit; }
header_remove('Pragma');
header('Cache-Control: private, max-age=86400');   // a finished file never changes
header('Content-Type: ' . ($m[2] === 'ts' ? 'video/mp2t' : 'image/jpeg'));
header('Content-Length: ' . filesize($path));
readfile($path);
