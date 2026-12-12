<?php // GET — JPG poster z tmpfs (snap_<src>.jpg) z no-cache headerami zeby Safari nie buforowal
$src = $_GET['src'] ?? '';
if (!in_array($src, $go2rtc_valid, true)) { http_response_code(400); exit; }
// Snapshoty robi snapshot_refresh tylko dla JEDNEJ jakosci na kamere (parking_sd, basen_hd...).
// Gdy pytanie idzie o ta druga, oddajemy kadr z tej samej kamery — ten sam widok, inna rozdzielczosc.
$file = "/tmp/tymos/snap_{$src}.jpg";
if (!is_file($file)) {
    $alt  = (substr($src, -3) === '_hd') ? substr($src, 0, -3) . '_sd' : substr($src, 0, -3) . '_hd';
    $file = "/tmp/tymos/snap_{$alt}.jpg";
}
if (!is_file($file)) { http_response_code(404); exit; }
// Light WebP copy (snapshot_refresh.php) — several times smaller, matters over VPN. Only when it is
// not older than the JPG, so a stuck WebP generation never shows a stale frame.
$type = 'image/jpeg';
$webp = substr($file, 0, -4) . '.webp';
if (is_file($webp) && filemtime($webp) >= filemtime($file)) { $file = $webp; $type = 'image/webp'; }
// t=1: 192 px thumbnail for the camera switch tiles (same freshness rule, else the normal copy).
if (!empty($_GET['t'])) {
    $thumb = substr($file, 0, strrpos($file, '.')) . '_t.webp';
    if (is_file($thumb) && filemtime($thumb) >= filemtime($file) - 1) { $file = $thumb; $type = 'image/webp'; }
}
header_remove('Cache-Control');
header_remove('Pragma');
header_remove('Expires');
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Content-Type: ' . $type);
readfile($file);
