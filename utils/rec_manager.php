<?php
/**
 * TymOS nagrania (wersja RAM): co 5 s decyduje, ktore segmenty HD zostaja w /run/tymosrec.
 *
 *  - Bufor przed zdarzeniem: ostatnie PRE_SEC kazdej kamery zostaja zawsze.
 *  - Okno zdarzenia: [zdarzenie - WIN_SEC, zdarzenie + WIN_SEC] na WSZYSTKICH kamerach. Zdarzenia
 *    (tabela rec_events) wpisuje actions/alarm_notify.php. Nakladajace sie okna lacza sie same,
 *    bo segment zostaje, gdy dotyka KTOREGOKOLWIEK okna.
 *  - Reszta segmentow HD jest kasowana. Gdy mimo to HD > HD_CAP, kasujemy najstarsze.
 *  - Podglad 24/7 (prev/*.jpg) zostaje caly, az przekroczy PREV_CAP — wtedy najstarsze.
 *    Male klatki (s_) robi utils/rec_camera.sh, pelne co FULL_SEC (f_) — ten skrypt z go2rtc.
 *  - archive.list: gotowe segmenty z okien zdarzen ("kam plik rozmiar") — z tej listy zdalny serwer
 *    archiwum (poza repo) sciaga je do siebie co ~20 s; po wypadnieciu z RAM historia bierze je stamtad.
 *    Pi niczego nie wysyla samo: gdy nie ma polaczenia, nic sie nie kolejkuje — limity RAM dzialaja jak
 *    zawsze, a czego archiwum nie zdazy sciagnac, przepada (dziura w nagraniu).
 *  - archive.ok: dotykany co PING_SEC, gdy archiwum odpowiada na /ping (timeout 3 s). Strona historii
 *    po nim poznaje, ze archiwum jest nieosiagalne, i nie probuje go (plansza zamiast zawieszenia).
 * Limity dobrane pod tmpfs 800 MB (run-tymosrec.mount). Przy dysku SSD zmienia sie tylko liczby.
 */
require_once '/opt/tymos/tymos/config.inc.php';
// File names come from ffmpeg -strftime = system local time; PHP on the Pi defaults to UTC.
date_default_timezone_set('Europe/Warsaw');

const ROOT     = '/run/tymosrec';
const CAMS     = ['parking', 'basen', 'dzwonek'];
const PRE_SEC  = 120;
const WIN_SEC  = 120;
const SEG_SEC  = 10;
const HD_CAP   = 600 * 1024 * 1024;
const PREV_CAP = 150 * 1024 * 1024;
const TICK     = 5;
const FULL_SEC = 300;   // full-resolution preview frame every 5 min (go2rtc /api/frame.jpeg)
const PING_SEC = 30;
const G2R_SRC  = ['parking' => 'parking_hd', 'basen' => 'basen_hd', 'dzwonek' => 'doorbell_hd'];

function seg_ts(string $f): int {   // .../20261214-193554.ts (or s_/f_ prefix) -> epoch
    return preg_match('/(\d{8})-(\d{6})\.\w+$/', $f, $m)
        ? (int)strtotime("{$m[1]} " . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2))
        : 0;
}

$db = null;
$lastFull = 0; $lastPing = 0;
while (true) {
    $now = time();
    if (defined('REC_ARCHIVE_URL') && REC_ARCHIVE_URL && $now - $lastPing >= PING_SEC) {
        $lastPing = $now;
        $pong = @file_get_contents(REC_ARCHIVE_URL . '/ping', false, stream_context_create(['http' => ['timeout' => 3]]));
        if ($pong === 'ok') @touch(ROOT . '/archive.ok');
        $now = time();
    }
    if ($now - $lastFull >= FULL_SEC) {
        $lastFull = $now;
        $ctx = stream_context_create(['http' => ['timeout' => 8]]);
        foreach (G2R_SRC as $cam => $src) {
            $jpg = @file_get_contents("http://127.0.0.1:1984/api/frame.jpeg?src=$src", false, $ctx);
            if ($jpg !== false && strlen($jpg) > 1000) @file_put_contents(ROOT . "/prev/$cam/f_" . date('Ymd-His', $now) . '.jpg', $jpg);
        }
        $now = time();
    }
    if (!$db || !@$db->ping()) {
        $db = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_TYM, DB_PORT);
        if ($db->connect_error) { $db = null; sleep(TICK); continue; }
    }

    // Windows of all events that could still touch a segment in RAM.
    $win = [];
    $r = $db->query("SELECT ts FROM rec_events WHERE ts >= " . ($now - 86400));
    while ($r && $row = $r->fetch_row()) $win[] = [(int)$row[0] - WIN_SEC, (int)$row[0] + WIN_SEC];

    $kept = [];   // [ts, path, size] of HD segments that survive this pass
    $arch = [];   // finished segments inside event windows -> remote archive
    foreach (CAMS as $cam) {
        $files = glob(ROOT . "/hd/$cam/*.ts") ?: [];
        sort($files);
        $n = count($files);
        for ($i = 0; $i < $n; $i++) {
            $s = seg_ts($files[$i]);
            $e = ($i + 1 < $n) ? seg_ts($files[$i + 1]) : $now;   // the last one is still being written
            if ($i + 1 < $n) foreach ($win as [$a, $b]) { if ($s < $b && $e > $a) { $arch[] = "$cam " . basename($files[$i]) . ' ' . @filesize($files[$i]); break; } }
            if ($i + 1 >= $n || $e > $now - PRE_SEC) { $kept[] = [$s, $files[$i], @filesize($files[$i])]; continue; }
            $keep = false;
            foreach ($win as [$a, $b]) { if ($s < $b && $e > $a) { $keep = true; break; } }
            if ($keep) $kept[] = [$s, $files[$i], @filesize($files[$i])];
            else @unlink($files[$i]);
        }
    }

    @file_put_contents(ROOT . '/archive.list.tmp', implode("\n", $arch) . "\n");
    @rename(ROOT . '/archive.list.tmp', ROOT . '/archive.list');

    // Hard limits: oldest first (the segment being written is always the newest of its camera).
    usort($kept, fn($x, $y) => $x[0] <=> $y[0]);
    $sum = array_sum(array_column($kept, 2));
    foreach ($kept as [$s, $f, $sz]) {
        if ($sum <= HD_CAP || $s > $now - PRE_SEC) break;
        @unlink($f); $sum -= $sz;
    }

    $prev = [];
    foreach (CAMS as $cam) foreach (glob(ROOT . "/prev/$cam/*.jpg") ?: [] as $f) {
        $sz = @filesize($f);
        if ($sz === 0 && seg_ts($f) < $now - 60) { @unlink($f); continue; }   // cut off by a restart
        $prev[] = [seg_ts($f), $f, $sz];
    }
    usort($prev, fn($x, $y) => $x[0] <=> $y[0]);
    $sum = array_sum(array_column($prev, 2));
    foreach ($prev as [$s, $f, $sz]) { if ($sum <= PREV_CAP) break; @unlink($f); $sum -= $sz; }

    // Events older than anything left in RAM are useless for windows; keep a day for the timeline.
    if ($now % 3600 < TICK) $db->query("DELETE FROM rec_events WHERE ts < " . ($now - 7 * 86400));

    sleep(TICK);
}
