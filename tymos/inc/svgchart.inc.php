<?php
/**
 * inc/svgchart.inc.php — maly wykres liniowy w SVG, czytelny BEZ legendy (2026-12-16, user: "milion
 * kresek i bez legendy nie wiadomo co jest czym").
 *
 *  - kazda linia ma podpis przy SWOIM koncu: nazwa + ostatnia wartosc, w kolorze linii
 *    (podpisy sa rozsuwane, zeby na siebie nie wchodzily, i laczone z punktem cienka kreska)
 *  - pole miedzy dwiema liniami moze byc zamalowane (np. "o tyle rekuperator ogrzal powietrze")
 *  - pasy w tle po osi X z opisem (np. wyzszy bieg wentylatorow)
 * viewBox 560 szerokosci (nie 800 jak PNG): na telefonie tekst wychodzi ~9-10 px, a nie ~6.
 * Wektor, wiec ostry na kazdym ekranie; kolory i czcionka jak w reszcie kart.
 *
 * svgchart([
 *   'h' => 190, 'n' => 24,                    // wysokosc (viewBox 800 x h), liczba punktow
 *   'xlabel' => fn($i) => $i % 3 ? '' : $i,   // podpis osi X
 *   'min' => null, 'max' => null,             // os Y; null = z danych
 *   'min_span' => 4,                          // najmniejszy zakres osi Y (male wahania nie urosna)
 *                                             // dane >= 0 i brak 'min' -> os Y od 0
 *   'dec' => 0, 'unit' => '°',                // etykiety osi Y
 *   'series' => [[ 'data' => [...], 'color' => '#ffa726', 'w' => 3, 'dash' => '', 'name' => 'do domu',
 *                  'fmt' => fn($v) => '20,1°', 'faint' => false ]],
 *   'fills'  => [[ 'lo' => 0, 'hi' => 1, 'color' => '#ffa726', 'op' => .22 ]],   // indeksy serii
 *   'xbands' => [[ 'from' => 3, 'to' => 6, 'color' => '#42a5f5', 'op' => .10, 'text' => 'bieg II' ]],
 *   'vgrid'  => [24, 48, ...],               // pionowe linie (np. granice dni)
 *   'strips' => [[ 'label' => 'grzałka', 'color' => '#f44336', 'on' => [bool|null, ...] ]],  // waskie paski stanu na dole
 *   'now'    => 123,                         // indeks "teraz": przerywana pionowa linia
 *   'ticks'  => [12, 24, ...],               // male kreski pod osia (np. co godzine)
 *   series[]['area'] => .1                    // delikatne pole pod linia
 *   'notes'  => [[ 'i' => 4, 'v' => 210, 'text' => 'nagrzewnica ~210 W', 'color' => '#ef5350' ]],
 * ])
 */
if (!function_exists('svgchart')) {
function svgchart(array $o): string
{
    $W = 560; $H = (int)(($o['h'] ?? 190) * .8);   // narrow viewBox = bigger text on a phone (~310 px)
    $n = max(2, (int)($o['n'] ?? 24));
    $L = 54; $R = 182; $T = 12; $B = 26;            // R: room for the end labels
    $PW = $W - $L - $R; $PH = $H - $T - $B;
    $series = $o['series'] ?? [];
    // State strips (heater on, decision...) sit in their own rows at the bottom of the plot;
    // the lines get the space above them. A chart of strips only has no Y axis at all.
    $strips = $o['strips'] ?? []; $SROW = 17;   // row pitch: the label (14) must fit
    $stripTop = $T + $PH - count($strips) * $SROW;
    $onlyStrips = !$series && $strips;
    if ($strips && !$onlyStrips) $PH -= count($strips) * $SROW + 6;

    $vals = [];
    foreach ($series as $s) foreach ($s['data'] as $v) if ($v !== null) $vals[] = (float)$v;
    $lo = $o['min'] ?? ($vals ? min($vals) : 0); $hi = $o['max'] ?? ($vals ? max($vals) : 1);
    $span = max($hi - $lo, (float)($o['min_span'] ?? 1));
    if (!isset($o['min'])) $lo = ($lo + $hi) / 2 - $span / 2 - $span * .06;
    // 2026-12-16 (user): data never below zero (litres, kWh, %) -> axis starts at 0, no empty negative band
    if (!isset($o['min']) && $vals && min($vals) >= 0 && $lo < 0) $lo = 0;
    if (!isset($o['max'])) $hi = $lo + $span * 1.12;
    if (isset($o['min']) && isset($o['max'])) { $lo = (float)$o['min']; $hi = (float)$o['max']; }
    $x = fn($i) => $L + $i * $PW / ($n - 1);
    $y = fn($v) => $T + $PH - ((float)$v - $lo) / ($hi - $lo) * $PH;
    $f = fn($v) => number_format((float)$v, 1, '.', '');

    $out = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" width="100%" style="display:block;font-family:inherit" xmlns="http://www.w3.org/2000/svg">';

    // background bands along X (under everything)
    foreach ($o['xbands'] ?? [] as $b) {
        $x0 = $x(max(0, $b['from'] - .5)); $x1 = $x(min($n - 1, $b['to'] + .5));
        $out .= '<rect x="' . $f($x0) . '" y="' . $T . '" width="' . $f(max(2, $x1 - $x0)) . '" height="' . $PH . '" fill="' . $b['color'] . '" fill-opacity="' . ($b['op'] ?? .1) . '"/>';
        if (!empty($b['text']) && $x1 - $x0 > 40)
            $out .= '<text x="' . $f(($x0 + $x1) / 2) . '" y="' . ($T + 15) . '" text-anchor="middle" font-size="15.5" fill="' . $b['color'] . '" fill-opacity=".9">' . htmlspecialchars($b['text']) . '</text>';
    }

    // grid + Y labels (4-5 round steps)
    if (!$onlyStrips) {
    $raw = ($hi - $lo) / 4; $mag = 10 ** floor(log10($raw)); $step = $mag;
    foreach ([1, 2, 2.5, 5, 10] as $m) if ($mag * $m >= $raw) { $step = $mag * $m; break; }
    $dec = (int)($o['dec'] ?? 0); $unit = $o['unit'] ?? '';
    for ($v = ceil($lo / $step) * $step; $v <= $hi + 1e-9; $v += $step) {
        $yy = $f($y($v));
        $out .= '<line x1="' . $L . '" x2="' . ($L + $PW) . '" y1="' . $yy . '" y2="' . $yy . '" stroke="#ffffff" stroke-opacity=".07"/>';
        $out .= '<text x="' . ($L - 8) . '" y="' . $yy . '" dy="5" text-anchor="end" font-size="15.5" fill="#8a8a8a">' . number_format($v, $dec, ',', '') . $unit . '</text>';
    }
    }
    foreach (array_values($strips) as $k => $st) {   // one row per strip, runs of "on" as rounded bars
        $yy = $stripTop + $k * $SROW + 2; $run = null;
        $out .= '<rect x="' . $L . '" y="' . $yy . '" width="' . $PW . '" height="' . ($SROW - 8) . '" rx="3" fill="#ffffff" fill-opacity=".03"/>';
        for ($i = 0; $i <= $n; $i++) {
            $on = $i < $n && !empty($st['on'][$i]);
            if ($on && $run === null) $run = $i;
            if (!$on && $run !== null) {
                $x0 = $x(max(0, $run - .5)); $x1 = $x(min($n - 1, $i - .5));
                $out .= '<rect x="' . $f($x0) . '" y="' . $yy . '" width="' . $f(max(2, $x1 - $x0)) . '" height="' . ($SROW - 8) . '" rx="2" fill="' . $st['color'] . '" fill-opacity="' . ($st['op'] ?? .85) . '"/>';
                $run = null;
            }
        }
        $out .= '<text x="' . ($L + $PW + 14) . '" y="' . ($yy + ($SROW - 8) / 2) . '" dy="5" font-size="14" fill="' . $st['color'] . '">' . htmlspecialchars($st['label']) . '</text>';
    }
    if (isset($o['now'])) {
        $xn = $f($x($o['now']));
        $out .= '<line x1="' . $xn . '" x2="' . $xn . '" y1="' . $T . '" y2="' . ($stripTop + count($strips) * $SROW) . '" stroke="#ffffff" stroke-opacity=".45" stroke-dasharray="4 4"/>';
    }
    // vertical lines (e.g. day boundaries in a month of hourly points)
    foreach ($o['vgrid'] ?? [] as $vi) {
        $xx = $f($x($vi));
        $out .= '<line x1="' . $xx . '" x2="' . $xx . '" y1="' . $T . '" y2="' . ($stripTop + count($strips) * $SROW) . '" stroke="#ffffff" stroke-opacity=".22" stroke-dasharray="3 4"/>';
    }
    // small ticks under the plot (e.g. every hour, when the labels are every 4 h)
    $yb = $stripTop + count($strips) * $SROW;
    foreach ($o['ticks'] ?? [] as $ti) {
        $xx = $f($x($ti));
        $out .= '<line x1="' . $xx . '" x2="' . $xx . '" y1="' . ($yb + 1) . '" y2="' . ($yb + 5) . '" stroke="#ffffff" stroke-opacity=".35"/>';
    }
    // X labels: small font; smaller still when dense (every hour of a day = 24 labels)
    $xl = [];
    for ($i = 0; $i < $n; $i++) { $t = isset($o['xlabel']) ? (string)$o['xlabel']($i) : (string)$i; if ($t !== '') $xl[$i] = $t; }
    $xfs = count($xl) > 14 ? 10.5 : 12.5;
    foreach ($xl as $i => $t)
        $out .= '<text x="' . $f($x($i)) . '" y="' . ($H - 9) . '" text-anchor="middle" font-size="' . $xfs . '" fill="#8a8a8a">' . $t . '</text>';

    // filled area between two series, per run where both have values
    foreach ($o['fills'] ?? [] as $fl) {
        $a = $series[$fl['lo']]['data']; $b = $series[$fl['hi']]['data']; $run = [];
        for ($i = 0; $i <= $n; $i++) {
            if ($i < $n && $a[$i] !== null && $b[$i] !== null) { $run[] = $i; continue; }
            if (count($run) > 1) {
                $pts = [];
                foreach ($run as $j) $pts[] = $f($x($j)) . ',' . $f($y($b[$j]));
                foreach (array_reverse($run) as $j) $pts[] = $f($x($j)) . ',' . $f($y($a[$j]));
                $out .= '<polygon points="' . implode(' ', $pts) . '" fill="' . $fl['color'] . '" fill-opacity="' . ($fl['op'] ?? .2) . '"/>';
            }
            $run = [];
        }
    }

    // lines; remember the last point of each for its label
    $ends = [];
    foreach ($series as $k => $s) {
        $d = ''; $pen = false; $last = null;
        for ($i = 0; $i < $n; $i++) {
            $v = $s['data'][$i] ?? null;
            if ($v === null) { $pen = false; continue; }
            $d .= ($pen ? 'L' : 'M') . $f($x($i)) . ' ' . $f($y($v)); $pen = true; $last = $i;
        }
        if ($last === null) continue;
        $w = $s['w'] ?? 3;
        if (!empty($s['area'])) {   // soft fill from the line down to the bottom, per run
            $run = [];
            for ($i = 0; $i <= $n; $i++) {
                if ($i < $n && ($s['data'][$i] ?? null) !== null) { $run[] = $i; continue; }
                if (count($run) > 1) {
                    $pts = [$f($x($run[0])) . ',' . ($T + $PH)];
                    foreach ($run as $j) $pts[] = $f($x($j)) . ',' . $f($y($s['data'][$j]));
                    $pts[] = $f($x(end($run))) . ',' . ($T + $PH);
                    $out .= '<polygon points="' . implode(' ', $pts) . '" fill="' . $s['color'] . '" fill-opacity="' . $s['area'] . '"/>';
                }
                $run = [];
            }
        }
        $out .= '<path d="' . $d . '" fill="none" stroke="' . $s['color'] . '" stroke-width="' . $w . '" stroke-linejoin="round" stroke-linecap="round"'
              . (!empty($s['dash']) ? ' stroke-dasharray="' . $s['dash'] . '"' : '') . (!empty($s['faint']) ? ' stroke-opacity=".75"' : '') . '/>';
        // a single point (start of the day) would be invisible as a path
        if (empty($s['nodot'])) $out .= '<circle cx="' . $f($x($last)) . '" cy="' . $f($y($s['data'][$last])) . '" r="' . ($w + 1.5) . '" fill="' . $s['color'] . '"/>';
        if (!empty($s['name']))
            $ends[] = ['k' => $k, 'px' => $x($last), 'py' => $y($s['data'][$last]), 'ly' => $y($s['data'][$last]),
                       'text' => $s['name'] . ' ' . ($s['fmt'] ?? fn($v) => $v)($s['data'][$last]), 'color' => $s['color'], 'faint' => !empty($s['faint'])];
    }

    // end labels: right of the newest point (today: in the empty rest of the day), pushed apart
    usort($ends, fn($p, $q) => $p['ly'] <=> $q['ly']);
    $gap = 18;
    for ($i = 1; $i < count($ends); $i++) if ($ends[$i]['ly'] - $ends[$i - 1]['ly'] < $gap) $ends[$i]['ly'] = $ends[$i - 1]['ly'] + $gap;
    $over = $ends ? end($ends)['ly'] - ($T + $PH) : 0;
    if ($over > 0) foreach ($ends as &$e) $e['ly'] -= $over; unset($e);
    for ($i = count($ends) - 2; $i >= 0; $i--) if ($ends[$i + 1]['ly'] - $ends[$i]['ly'] < $gap) $ends[$i]['ly'] = $ends[$i + 1]['ly'] - $gap;
    $lx = $ends ? max(array_column($ends, 'px')) + 14 : 0;
    foreach ($ends as $e) {
        if (abs($e['ly'] - $e['py']) > 2 || $lx - $e['px'] > 20)
            $out .= '<path d="M' . $f($e['px'] + 6) . ' ' . $f($e['py']) . 'L' . $f($lx - 4) . ' ' . $f($e['ly']) . '" stroke="' . $e['color'] . '" stroke-opacity=".45" stroke-width="1.2" fill="none"/>';
        $out .= '<text x="' . $f($lx) . '" y="' . $f($e['ly']) . '" dy="5" font-size="15" fill="' . $e['color'] . '"' . ($e['faint'] ? ' fill-opacity=".8"' : '') . '>'
              . htmlspecialchars($e['text']) . '</text>';
    }
    // free notes at a data point (e.g. "nagrzewnica ~210 W" over the peak of an area)
    foreach ($o['notes'] ?? [] as $nt) {
        $tx = $x($nt['i']); $anchor = $tx > $L + $PW * .75 ? 'end' : ($tx < $L + $PW * .2 ? 'start' : 'middle');
        $out .= '<text x="' . $f($tx) . '" y="' . $f(max($T + 12, $y($nt['v']) - 8)) . '" text-anchor="' . $anchor . '" font-size="15" fill="' . $nt['color'] . '">' . htmlspecialchars($nt['text']) . '</text>';
    }
    return $out . '</svg>';
}
}
