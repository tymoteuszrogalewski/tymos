<?php
/**
 * Nagrania kamer — wspolne dla api/rec_*.inc.php i rec.php.
 * Pliki pisze utils/rec_camera.sh do /run/tymosrec (tmpfs), sprzata utils/rec_manager.php.
 *   hd/<kam>/YYYYmmdd-HHMMSS.ts     segmenty HD ~10 s (czas = start segmentu, czas lokalny)
 *   prev/<kam>/s_*.jpg / f_*.jpg    podglad: mala klatka co 10 s / pelna co 5 min
 *   remote.list                     "kam plik rozmiar": segmenty w archiwum zdalnym (pisze je tam
 *                                   serwer archiwum); te, ktorych nie ma juz w RAM, ida przez rec_file
 *                                   z REC_ARCHIVE_URL (tylko config.inc.php, nie w repo)
 *   archive.ok                      dotykany przez rec_manager.php, gdy archiwum odpowiada na /ping;
 *                                   starszy niz REC_ARCH_TTL = archiwum niedostepne (np. brak internetu):
 *                                   jego segmenty/klatki znikaja z odtwarzania (dziura z plansza), a os
 *                                   czasu pokazuje je osobno jako "off"
 */
date_default_timezone_set('Europe/Warsaw');   // names come from ffmpeg -strftime (local time)

const REC_ROOT = '/run/tymosrec';
const REC_CAMS = ['parking' => 'Parking', 'basen' => 'Basen', 'dzwonek' => 'Dzwonek'];
const REC_GAP  = 16;   // seconds between segment starts above which the recording has a hole
const REC_ARCH_TTL = 75;   // archive.ok older than this = remote archive unreachable

/** Remote archive configured AND answering (probe by rec_manager.php every 30 s). */
function rec_archive_up(): bool {
    static $up = null;
    if ($up === null) $up = defined('REC_ARCHIVE_URL') && REC_ARCHIVE_URL
        && (int)@filemtime(REC_ROOT . '/archive.ok') > time() - REC_ARCH_TTL;
    return $up;
}

function rec_ts(string $f): int {
    return preg_match('/(\d{8})-(\d{6})\.\w+$/', $f, $m)
        ? (int)strtotime("{$m[1]} " . substr($m[2], 0, 2) . ':' . substr($m[2], 2, 2) . ':' . substr($m[2], 4, 2))
        : 0;
}

/** Remote archive: [cam => [file => size]] (empty without remote.list or REC_ARCHIVE_URL). */
function rec_remote(): array {
    static $r = null;
    if ($r !== null) return $r;
    $r = [];
    if (!defined('REC_ARCHIVE_URL') || !REC_ARCHIVE_URL) return $r;
    foreach (@file(REC_ROOT . '/remote.list', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        $p = explode(' ', $l);
        if (count($p) === 3 && isset(REC_CAMS[$p[0]])) $r[$p[0]][$p[1]] = (int)$p[2];
    }
    return $r;
}

/** HD segments of a camera: [[start, dur, basename, remote], ...], oldest first, local RAM merged
 *  with the remote archive (remote = only in the archive), WITHOUT the local one being written.
 *  Archive unreachable: its segments are left out (a hole) unless $offline — then ONLY those. */
function rec_segments(string $cam, bool $offline = false): array {
    $files = array_map('basename', glob(REC_ROOT . "/hd/$cam/*.ts") ?: []);
    sort($files);
    $writing = $files ? array_pop($files) : null;
    if ($offline) {
        if (rec_archive_up()) return [];
        $names = array_values(array_diff(array_keys(rec_remote()[$cam] ?? []), $files, [$writing]));
        sort($names);
        $out = [];
        foreach ($names as $i => $n) {   // nominal 10 s each: only drawn, never played
            $s = rec_ts($n); $d = isset($names[$i + 1]) ? min(10, rec_ts($names[$i + 1]) - $s) : 10;
            if ($d > 0) $out[] = [$s, $d, $n, true];
        }
        return $out;
    }
    $all = array_fill_keys($files, false);
    if (rec_archive_up()) foreach (rec_remote()[$cam] ?? [] as $f => $sz) if (!isset($all[$f]) && $f !== $writing) $all[$f] = true;
    ksort($all);
    $names = array_keys($all);
    if ($writing) $names[] = $writing;   // only as the successor of the last finished one
    $out = [];
    for ($i = 0; $i < count($names) && $names[$i] !== $writing; $i++) {
        $s = rec_ts($names[$i]);
        $d = isset($names[$i + 1]) ? rec_ts($names[$i + 1]) - $s : 10;
        if ($d <= 0) continue;
        if ($d > REC_GAP) $d = 10;   // segment before a hole: assume the nominal length
        $out[] = [$s, $d, $names[$i], $all[$names[$i]]];
    }
    return $out;
}

/** Preview frames of a camera, RAM + remote archive: ['s' => [ts => [name, remote]], 'f' => ...],
 *  sorted by time (s_ small every 10 s, f_ full every 5 min). Local wins over remote. */
function rec_frames(string $cam): array {
    $out = ['s' => [], 'f' => []];
    if (rec_archive_up()) {
        foreach (@file(REC_ROOT . '/remote_prev.list', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            if (strncmp($l, "$cam ", strlen($cam) + 1)) continue;
            $n = substr($l, strlen($cam) + 1);
            if (preg_match('/^([sf])_\d{8}-\d{6}\.jpg$/', $n, $m)) $out[$m[1]][rec_ts($n)] = [$n, true];
        }
    }
    foreach (glob(REC_ROOT . "/prev/$cam/*.jpg") ?: [] as $f) {
        if (@filesize($f) < 1000) continue;
        $n = basename($f);
        $out[$n[0] === 'f' ? 'f' : 's'][rec_ts($n)] = [$n, false];
    }
    ksort($out['s']); ksort($out['f']);
    return $out;
}

/** Frame (full preferred) within $maxd s of $t: [name, remote] or null. */
function rec_frame_at(array $fr, int $t, int $maxd = 12): ?array {
    foreach (['f', 's'] as $k) {
        $best = null; $bd = $maxd + 1;
        foreach ($fr[$k] as $ts => $v) { $d = abs($ts - $t); if ($d < $bd) { $bd = $d; $best = $v; } elseif ($ts > $t) break; }
        if ($best) return $best;
    }
    return null;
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
