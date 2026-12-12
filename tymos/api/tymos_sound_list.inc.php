<?php // GET
// Lista lektorow mp3 = zawartosc katalogu tymos/snd/. Nazwa dzwieku (tymos_sounds.sound) to
// nazwa pliku bez rozszerzenia — dzieki temu NOWY dzwiek wymaga tylko wgrania pliku, bez zmiany
// doorbell.inc.js (zmiana shella = pelne przeladowanie kiosku i tapniecie w ekran na iOS).
// `m` = "<mtime>-<size>", goes into the URL as the file version: a replaced recording gets a new URL
// and the kiosk fetches it by itself. Size is part of it because snd/ is cached as immutable
// (.htaccess): a half-uploaded file (scp in progress) must not stay cached under the final URL.
$out = [];
foreach (glob(__DIR__ . '/../snd/*.mp3') as $f) {
    clearstatcache(true, $f);
    $out[] = ['n' => basename($f, '.mp3'), 'm' => (int)@filemtime($f) . '-' . (int)@filesize($f)];
}
echo json_encode($out);
