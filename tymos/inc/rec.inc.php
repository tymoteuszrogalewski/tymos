<?php
/**
 * Nagrania kamer — wspolne dla api/rec_*.inc.php i rec.php.
 * Pliki pisze utils/rec_camera.sh do /run/tymosrec (tmpfs), sprzata utils/rec_manager.php.
 *   hd/<kam>/YYYYmmdd-HHMMSS.ts     segmenty HD ~10 s (czas = start segmentu, czas lokalny)
 *   prev/<kam>/s_*.jpg / f_*.jpg    podglad: mala klatka co 10 s / pelna co 5 min
 */
date_default_timezone_set('Europe/Warsaw');   // names come from ffmpeg -strftime (local time)

const REC_ROOT = '/run/tymosrec';
const REC_CAMS = ['parking' => 'Parking', 'basen' => 'Basen', 'dzwonek' => 'Dzwonek'];
const REC_GAP  = 16;   // seconds between segment starts above which the recording has a hole

function rec_ts(string $f): int {
    return preg_match('/(\d{8})-(\d{6})\.\w+$/', $f, $m)
        ? (int)strtotime("{$m[1]} " . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2))
        : 0;
}

/** HD segments of a camera: [[start, dur, basename], ...], oldest first, WITHOUT the one being written. */
function rec_segments(string $cam): array {
    $files = glob(REC_ROOT . "/hd/$cam/*.ts") ?: [];
    sort($files);
    $out = [];
    for ($i = 0; $i + 1 < count($files); $i++) {
        $s = rec_ts($files[$i]); $n = rec_ts($files[$i + 1]);
        $d = $n - $s;
        if ($d <= 0) continue;
        if ($d > REC_GAP) $d = 10;   // segment before a hole: assume the nominal length
        $out[] = [$s, $d, basename($files[$i])];
    }
    return $out;
}

/** Contiguous blocks: [[start, end], ...] */
function rec_blocks(array $segs): array {
    $b = [];
    foreach ($segs as [$s, $d]) {
        if ($b && $s - $b[count($b) - 1][1] <= REC_GAP - 10) $b[count($b) - 1][1] = $s + $d;
        else $b[] = [$s, $s + $d];
    }
    return $b;
}
