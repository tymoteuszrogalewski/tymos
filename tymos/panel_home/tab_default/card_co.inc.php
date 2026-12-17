<?php
/**
 * card_co — zakladka "C.O." w rozwinieciu rekuperatora (2026-12-16, user): grzanie i chlodzenie domu,
 * okresy Dzien/Tydzien/Miesiac/Rok jak zakladka Rekuperator (inc/reku_period.inc.php).
 *   1) Temperatury: salon, Liwia, na dworze (cien, slonce)
 *   2) Grzanie [W]: grzejnik salon dev1197 i Liwia dev850 (pomiar z gniazdek S60), nagrzewnica wodna
 *      za reku (dev16 = tylko pompka/wentylator ~5 W, cieplo z bufora -> szacunek z powietrza),
 *      nagrzewnica wstepna reku (elektryczna, tez szacunek; Zehnder nie wlicza jej w `power`)
 *      podlogowka lazienki (woda z bufora, stale ~103 W gdy pompka dev551 chodzi; kalibracja 2026-05)
 *   3) Chlodzenie: woda chlodnic (klimat_ai, 1 wiersz/min, 2 l/min kazda) + paski pracy
 * Params: view=daily|weekly|monthly|yearly.
 */
require_once __DIR__ . '/../../inc/reku_period.inc.php';
require_once __DIR__ . '/../../inc/svgchart.inc.php';
require_once __DIR__ . '/../../inc/outdoor_temps.inc.php';

$view = $_GET['view'] ?? 'daily';
$P = reku_period($view, '', (int)($_GET['back'] ?? 0));
$n = $P['n']; $start = $P['start']; $Y = ($P['view'] === 'yearly');
$end = $P['end'];
$W = "ts >= '{$start}' AND ts < '{$end}'";
$bk = $P['bk'];

// One AVG/SUM per bucket from a table; returns [col => [i => value]].
$agg = function (string $tbl, array $cols) use ($db, $bk, $W, $n) {
    $out = array_fill_keys(array_keys($cols), array_fill(0, $n, null));
    $sel = []; foreach ($cols as $k => $expr) $sel[] = "{$expr} AS `{$k}`";
    $res = $db->query("SELECT {$bk} AS i, " . implode(', ', $sel) . " FROM `{$tbl}` WHERE {$W} GROUP BY i");
    if ($res) while ($r = $res->fetch_assoc()) {
        $i = (int)$r['i']; if ($i < 0 || $i >= $n) continue;
        foreach ($cols as $k => $_) $out[$k][$i] = $r[$k] !== null ? (float)$r[$k] : null;
    }
    return $out;
};
$r1 = fn($a, $d = 1) => array_map(fn($v) => $v === null ? null : round($v, $d), $a);

// 1) temperatures
$salon  = $r1($agg('device684',  ['t' => 'AVG(temperature)'])['t']);
$liwia  = $r1($agg('device849',  ['t' => 'AVG(temperature)'])['t']);
$cien   = $r1($agg('device10',   ['t' => 'AVG(temperature)'])['t']);
$slonce = outdoor_sun_fix_series($r1($agg('device1043', ['t' => 'AVG(temperature)'])['t']), $cien);

// 2) heating, W (average over the point = duty cycle x heater power)
// Oil radiators (~530 W) cycle on/off: AVG = what they really used (user 16.12: no MAX layer, ~530 W is known).
$gSal = $r1($agg('device1197', ['p' => 'AVG(power)'])['p'], 0);
$gLiw = $r1($agg('device850',  ['p' => 'AVG(power)'])['p'], 0);
// Pre-heater (electric, in the reku): P = 0.335 W per (m3/h * K), same as card_reku_fans.
$rk = $agg('device527', [
    'pre' => 'AVG(supply_fan_flow * GREATEST(0, pre_heater_temp_after - pre_heater_temperature_before)) * 0.335',
    'sf'  => 'AVG(supply_fan_flow)', 'st' => 'AVG(supply_air_temperature)',
]);
$PRE_MIN = $Y ? 3 : 15;
$erv = array_map(fn($v) => ($v !== null && $v >= $PRE_MIN) ? round($v) : null, $rk['pre']);
// Water post-heater behind the reku: heat it gives the supply air = 0.335 * flow * (after - before),
// "after" = dev851 in the duct (reports only on change -> carried forward on hourly points),
// counted only while its pump/fan plug dev16 was on.
$ph = $agg('device851', ['t' => 'AVG(temperature)'])['t'];
if ($P['hours'] === 1) {
    $prev = null; $run = 0;
    for ($i = 0; $i <= min($n - 1, $P['last']); $i++) {
        if ($ph[$i] !== null) { $prev = $ph[$i]; $run = 0; continue; }
        if ($prev !== null && ++$run <= 6) $ph[$i] = $prev;
    }
}
$on16 = $agg('device16', ['f' => 'AVG(power > 2)'])['f'];
$nagr = [];
for ($i = 0; $i < $n; $i++) {
    $v = ($ph[$i] !== null && $rk['st'][$i] !== null && $rk['sf'][$i] !== null && ($on16[$i] ?? 0) > 0)
       ? 0.335 * $rk['sf'][$i] * max(0, $ph[$i] - $rk['st'][$i]) : null;   // dev851 average already reflects a partly-on hour
    $nagr[$i] = ($v !== null && $v >= ($Y ? 5 : 30)) ? round($v) : null;
}
// Bathroom floor heating: water from the buffer, pump plug dev551 (~4 W) has no heat sensor.
// Night calibration 2026-05 (buffer drop with vs without it): ~103 W of heat while the pump runs.
$PODL_W = 103;
$lazienka = array_map(fn($f) => $f !== null && $f > 0 ? round($f * $PODL_W) : null,
                      $agg('device551', ['f' => 'AVG(power > 2)'])['f']);
$kwh = function (array $a) use ($P) { $s = 0; foreach ($a as $v) if ($v !== null) $s += $v * $P['hours']; return $s / 1000; };

// 3) cooling: minutes of work per point (klimat_ai = 1 row/min), 2 l/min each cooler
$kl = $agg('klimat_ai', ['cs' => 'SUM(chlodnica_salon)', 'nv' => 'SUM(nawiew)', 'fc' => 'SUM(freecool)']);
$woda = []; $litres = 0;
for ($i = 0; $i < $n; $i++) {
    $l = (($kl['cs'][$i] ?? 0) + ($kl['nv'][$i] ?? 0)) * 2;
    $woda[$i] = $l > 0 ? $l : ($kl['cs'][$i] !== null && $i <= $P['last'] ? 0 : null);
    $litres += $l;
}
$on = fn(array $a) => array_map(fn($v) => $v !== null && $v > 0, $a);

$lw = $P['lw']; $vg = $P['vg']; $hx = $P['hx'];
$pl  = fn($v, $d = 1) => number_format((float)$v, $d, ',', '');
$deg = fn($v) => $pl($v) . '°C';
$wat = fn($v) => $pl($v, 0) . ' W';
$lu  = $Y ? 'l/dzień' : 'l/h';                 // one point = 1 day (year) or 1 hour (rest)
$lit = fn($v) => $pl($v, 0) . ' ' . $lu;
$sumK = fn($v) => $v >= 10 ? $pl($v, 0) : $pl($v, 1);
?>
<style>
.co-h{font-size:13px;color:#ddd;font-weight:600;margin:10px 0 0}
.co-n{font-size:11px;color:#888;margin:1px 0 2px;line-height:1.35}
</style>
<?php // period label: the nav row of the popup (card_reku_flow), not here ?>
<div class="co-h" style="margin-top:0">Temperatury</div>
<?= svgchart([
    'h' => 230, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'dec' => 0, 'unit' => '°C', 'min_span' => 10,
    'series' => [
        ['data' => $slonce, 'color' => '#ffb300', 'w' => 1.6 * $lw, 'name' => 'słońce', 'fmt' => $deg, 'faint' => true],
        ['data' => $cien,   'color' => '#64b5f6', 'w' => 2.4 * $lw, 'name' => 'cień', 'fmt' => $deg],
        ['data' => $liwia,  'color' => '#f48fb1', 'w' => 2.6 * $lw, 'name' => 'Liwia', 'fmt' => $deg],
        ['data' => $salon,  'color' => '#ef5350', 'w' => 2.6 * $lw, 'name' => 'salon', 'fmt' => $deg],
    ],
]) ?>
<div class="co-h">Grzanie</div>
<div class="co-n">salon <?= $sumK($kwh($gSal)) ?> kWh · Liwia <?= $sumK($kwh($gLiw)) ?> kWh · nagrzewnica (woda z bufora) ~<?= $sumK($kwh($nagr)) ?> kWh · wstępna ~<?= $sumK($kwh($erv)) ?> kWh · Łazienka ~<?= $sumK($kwh($lazienka)) ?> kWh</div>
<?= svgchart([
    'h' => 230, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'dec' => 0, 'min' => 0, 'min_span' => 100,
    'series' => [
        ['data' => $nagr, 'color' => '#ffa726', 'w' => 2 * $lw, 'name' => 'nagrzewnica', 'fmt' => $wat, 'area' => .15],
        ['data' => $erv,  'color' => '#ba68c8', 'w' => 2 * $lw, 'name' => 'wstępna reku', 'fmt' => $wat, 'area' => .15],
        ['data' => $lazienka, 'color' => '#4db6ac', 'w' => 2 * $lw, 'name' => 'Łazienka', 'fmt' => $wat, 'area' => .15],
        ['data' => $gLiw, 'color' => '#f48fb1', 'w' => 2 * $lw, 'name' => 'Liwia', 'fmt' => $wat, 'area' => .15],
        ['data' => $gSal, 'color' => '#ef5350', 'w' => 2 * $lw, 'name' => 'Salon', 'fmt' => $wat, 'area' => .15],
    ],
]) ?>
<div class="co-h">Chłodzenie</div>
<div class="co-n">woda chłodnic <?= $litres >= 1000 ? $pl($litres / 1000) . ' m³' : $pl($litres, 0) . ' l' ?></div>
<?= svgchart([
    'h' => 200, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'dec' => 0, 'unit' => $lu, 'min' => 0, 'min_span' => 10,
    'series' => [
        ['data' => $woda, 'color' => '#4fc3f7', 'w' => 2 * $lw, 'name' => 'woda', 'fmt' => $lit, 'area' => .2],
    ],
    'strips' => [
        ['label' => 'free-cooling',   'color' => '#66bb6a', 'on' => $on($kl['fc'])],
        ['label' => 'chłodnica salon', 'color' => '#64b5f6', 'on' => $on($kl['cs'])],
        ['label' => 'chłodnica reku',  'color' => '#1e88e5', 'on' => $on($kl['nv'])],
    ],
]) ?>
<?php
