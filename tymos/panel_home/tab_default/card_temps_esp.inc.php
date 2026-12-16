<?php
require_once __DIR__ . '/../../inc/reku_period.inc.php';
require_once __DIR__ . '/../../inc/svgchart.inc.php';

$DEV = 527; // device527 = Rekuperator ESP32
$DEV_POSTHEATER = 851; // device851 = SNZB-02P czujnik za nagrzewnica (PostHeater)

// SNZB-02P reports only on change: with a steady temperature (heater running evenly) it can stay
// silent for hours, which left holes in the hourly chart. Carry the last value forward through
// empty buckets, at most $maxGap buckets (longer silence = sensor really gone), never past $lastIdx (now).
if (!function_exists('_esp_ffill')) {
function _esp_ffill(array $a, ?float $seed, int $lastIdx, int $maxGap = 6): array {
    $prev = $seed; $run = 0;
    $n = min(count($a) - 1, $lastIdx);
    for ($i = 0; $i <= $n; $i++) {
        if ($a[$i] !== null) { $prev = $a[$i]; $run = 0; continue; }
        if ($prev !== null && ++$run <= $maxGap) $a[$i] = $prev;
    }
    return $a;
}

// Last PostHeater reading in the 6 h before $start, to seed the first buckets of the period.
function _esp_seed($db, int $dev, string $start, string $col): ?float {
    $r = $db->query("SELECT {$col} AS v FROM device{$dev} WHERE ts < '{$start}' AND ts >= '{$start}' - INTERVAL 6 HOUR
                     AND {$col} IS NOT NULL ORDER BY ts DESC LIMIT 1");
    $row = $r ? $r->fetch_assoc() : null;
    return $row ? (float)$row['v'] : null;
}
}

function _esp_enthalpy($t, $rh) {
    if ($t === null || $rh === null) return null;
    $ps = 610.78 * exp($t * 17.27 / ($t + 237.3));
    $pv = ($rh / 100.0) * $ps;
    $w  = 0.622 * $pv / (101325 - $pv);
    return 1.006 * $t + $w * (2501 + 1.86 * $t);
}

function _esp_calc_eff(&$raw, $n) {
    $eff_t = array_fill(0, $n, null);
    $eff_h = array_fill(0, $n, null);
    for ($i = 0; $i < $n; $i++) {
        $ts = $raw['supply'][$i]; $te = $raw['extract'][$i]; $to = $raw['outdoor'][$i];
        if ($ts !== null && $te !== null && $to !== null && abs($te - $to) > 1) {
            $v = round(($ts - $to) / ($te - $to) * 100, 1);
            $eff_t[$i] = ($v >= 0 && $v <= 100) ? $v : null;
        }
        $hs = _esp_enthalpy($ts, $raw['supply_h'][$i]);
        $he = _esp_enthalpy($te, $raw['extract_h'][$i]);
        $ho = _esp_enthalpy($to, $raw['outdoor_h'][$i]);
        if ($hs !== null && $he !== null && $ho !== null && abs($he - $ho) > 0.5) {
            $v = round(($hs - $ho) / ($he - $ho) * 100, 1);
            $eff_h[$i] = ($v >= 0 && $v <= 100) ? $v : null;
        }
    }
    return [$eff_t, $eff_h];
}

$view = $_GET['view'] ?? 'daily';
$today = date('Y-m-d');
$tbl = "device{$DEV}";
$allKeys = ['supply','extract','outdoor','exhaust','supply_h','extract_h','outdoor_h','exhaust_h','postheater','postheater_h'];

// 2026-12-16 (user): every period (Dzien/Tydzien/Miesiac/Rok) = the same small charts with labels
// at the lines (inc/svgchart.inc.php); the period itself (points, axis, boundaries) = inc/reku_period.inc.php.
$dateParam = (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) ? min($_GET['date'], $today) : $today;
$P = reku_period($view, $view === 'daily' && $dateParam !== $today ? $dateParam : '', (int)($_GET['back'] ?? 0));
$n = $P['n']; $start = $P['start'];
$end = $P['end'];

$raw = array_fill_keys($allKeys, array_fill(0, $n, null));
$res = $db->query("SELECT {$P['bk']} AS i,
    ROUND(AVG(supply_air_temperature),1) AS supply_t, ROUND(AVG(supply_air_humidity),0) AS supply_h,
    ROUND(AVG(extract_air_temperature),1) AS extract_t, ROUND(AVG(extract_air_humidity),0) AS extract_h,
    ROUND(AVG(outdoor_air_temperature),1) AS outdoor_t, ROUND(AVG(outdoor_air_humidity),0) AS outdoor_h,
    ROUND(AVG(exhaust_air_temperature),1) AS exhaust_t, ROUND(AVG(exhaust_air_humidity),0) AS exhaust_h
    FROM `{$tbl}` WHERE ts >= '{$start}' AND ts < '{$end}' GROUP BY i");
if ($res) while ($r = $res->fetch_assoc()) {
    $i = (int)$r['i']; if ($i < 0 || $i >= $n) continue;
    foreach (['supply','extract','outdoor','exhaust'] as $k) {
        $raw[$k][$i] = $r["{$k}_t"] !== null ? (float)$r["{$k}_t"] : null;
        $raw["{$k}_h"][$i] = $r["{$k}_h"] !== null ? (float)$r["{$k}_h"] : null;
    }
}
// PostHeater (device851)
$res = $db->query("SELECT {$P['bk']} AS i, ROUND(AVG(temperature),1) AS t, ROUND(AVG(humidity),0) AS hu FROM device{$DEV_POSTHEATER}
                   WHERE ts >= '{$start}' AND ts < '{$end}' GROUP BY i");
if ($res) while ($r = $res->fetch_assoc()) {
    $i = (int)$r['i']; if ($i < 0 || $i >= $n) continue;
    $raw['postheater'][$i] = $r['t'] !== null ? (float)$r['t'] : null;
    $raw['postheater_h'][$i] = $r['hu'] !== null ? (float)$r['hu'] : null;
}
if ($P['hours'] === 1) {   // hourly points: the silent sensor (see _esp_ffill)
    $raw['postheater']   = _esp_ffill($raw['postheater'],   _esp_seed($db, $DEV_POSTHEATER, $start, 'temperature'), $P['last']);
    $raw['postheater_h'] = _esp_ffill($raw['postheater_h'], _esp_seed($db, $DEV_POSTHEATER, $start, 'humidity'), $P['last']);
}

$lw = $P['lw']; $vg = $P['vg']; $hx = $P['hx'];
[$eff, ] = _esp_calc_eff($raw, $n);
$pl  = fn($v, $d = 1) => number_format((float)$v, $d, ',', '');
$deg = fn($v) => $pl($v) . '°C';
$pct = fn($v) => $pl($v, 0) . ' %';
?>
<style>
.rkd-h{font-size:13px;color:#ddd;font-weight:600;margin:10px 0 0}
.rkd-n{font-size:11px;color:#888;margin:1px 0 2px;line-height:1.35}
</style>
<?php // period label: the nav row of the popup (card_reku_flow), not here ?>
<div class="rkd-h" style="margin-top:0">Wymiennik</div>
<?= svgchart([
    'h' => 230, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'dec' => 0, 'unit' => '°C', 'min_span' => 10,
    'series' => [
        ['data' => $raw['outdoor'],    'color' => '#64b5f6', 'w' => 3 * $lw, 'name' => 'czerpnia',    'fmt' => $deg],
        ['data' => $raw['supply'],     'color' => '#ffa726', 'w' => 3 * $lw, 'name' => 'nawiew',    'fmt' => $deg],
        ['data' => $raw['postheater'], 'color' => '#ef5350', 'w' => 3 * $lw, 'name' => 'nagrzewnica', 'fmt' => $deg],
        ['data' => $raw['extract'],    'color' => '#bdbdbd', 'w' => 1.6 * $lw, 'name' => 'wywiew', 'fmt' => $deg, 'faint' => true],
        ['data' => $raw['exhaust'],    'color' => '#90a4ae', 'w' => 1.6 * $lw, 'name' => 'wyrzutnia', 'fmt' => $deg, 'faint' => true, 'dash' => '6 5'],
    ],
    'fills' => [['lo' => 0, 'hi' => 1, 'color' => '#ffa726', 'op' => .22], ['lo' => 1, 'hi' => 2, 'color' => '#ef5350', 'op' => .18]],
]) ?>

<div class="rkd-h">Sprawność odzysku</div>
<?php $effVals = array_filter($eff, fn($v) => $v !== null); ?>
<?= svgchart([
    'h' => 140, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'unit' => '%',
    'min' => $effVals ? min(60, floor(min($effVals) / 10) * 10) : 60, 'max' => 100,
    'series' => [['data' => $eff, 'color' => '#ba68c8', 'w' => 3 * $lw, 'name' => 'odzysk', 'fmt' => $pct]],
]) ?>

<div class="rkd-h">Wilgotność</div>
<?= svgchart([
    'h' => 140, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'unit' => '%', 'min' => 0, 'max' => 100,
    'series' => [
        ['data' => $raw['extract_h'], 'color' => '#4dd0e1', 'w' => 3 * $lw, 'name' => 'w domu', 'fmt' => $pct],
        ['data' => $raw['outdoor_h'], 'color' => '#64b5f6', 'w' => 1.8 * $lw, 'name' => 'na dworze', 'fmt' => $pct, 'faint' => true, 'dash' => '6 5'],
    ],
]) ?>
<?php
