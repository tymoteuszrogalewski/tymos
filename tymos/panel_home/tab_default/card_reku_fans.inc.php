<?php
require_once __DIR__ . '/../../inc/svgchart.inc.php';
require_once __DIR__ . '/../../inc/reku_period.inc.php';

// Wymiana powietrza + pobor pradu rekuperatora, kazdy okres (Dzien/Tydzien/Miesiac/Rok) w tym samym
// stylu co card_temps_esp (2026-12-16, user). Okres: inc/reku_period.inc.php.
$DEV = 527;
$tbl = "device{$DEV}";
$view = $_GET['view'] ?? 'daily';
$today = date('Y-m-d');
$dateParam = (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) ? min($_GET['date'], $today) : $today;
$P = reku_period($view, $view === 'daily' && $dateParam !== $today ? $dateParam : '', (int)($_GET['back'] ?? 0));
$n = $P['n']; $start = $P['start']; $Y = ($P['view'] === 'yearly');
$end = $P['end'];
$W = "ts >= '{$start}' AND ts < '{$end}'";

$supply = $exhaust = $power = $stage = $pre = array_fill(0, $n, null);
// Pre-heater (Zehnder's own, before the exchanger): NOT in `power` (28.11: heating 2-6 h, power
// stayed 23 W). Estimated from the air it warms: P = flow/3600 * 1.2 kg/m3 * 1005 J/kgK * dT
// = 0.335 W per (m3/h * K), averaged per point. Below PRE_MIN W = off (sensor noise).
$PRE_MIN = $Y ? 3 : 15;
$res = $db->query("SELECT {$P['bk']} AS i, ROUND(AVG(supply_fan_flow),1) AS sf, ROUND(AVG(exhaust_fan_flow),1) AS ef, ROUND(AVG(power),0) AS pw,
                   AVG(supply_fan_flow * GREATEST(0, pre_heater_temp_after - pre_heater_temperature_before)) * 0.335 AS pre
                   FROM `{$tbl}` WHERE {$W} AND supply_fan_flow IS NOT NULL GROUP BY i");
if ($res) while ($r = $res->fetch_assoc()) {
    $i = (int)$r['i']; if ($i < 0 || $i >= $n) continue;
    $supply[$i]  = $r['sf'] !== null ? (float)$r['sf'] : null;
    $exhaust[$i] = $r['ef'] !== null ? (float)$r['ef'] : null;
    $power[$i]   = $r['pw'] !== null ? (float)$r['pw'] : null;
    if ($r['pre'] !== null && (float)$r['pre'] >= $PRE_MIN) $pre[$i] = round((float)$r['pre']);
}
// Fan stage per point (the one that ran longest): background band when not the usual I.
$res = $db->query("SELECT {$P['bk']} AS i, fan_speed AS f, COUNT(*) AS c FROM `{$tbl}` WHERE {$W} AND fan_speed IS NOT NULL
                   GROUP BY i, fan_speed ORDER BY i, c");
if ($res) while ($r = $res->fetch_assoc()) { $i = (int)$r['i']; if ($i >= 0 && $i < $n) $stage[$i] = $r['f']; }   // ascending count: the last one wins

$lw = $P['lw']; $vg = $P['vg']; $hx = $P['hx'];
    // 2026-12-16 (user): os od 0 (wahania 2 m³/h nie udaja skokow), podpisy przy liniach,
    // bieg wentylatorow jako pas w tle, moc jako liczba (prawie stala linia nic nie mowila).
    $STG = ['Medium' => ['bieg II', '#42a5f5'], 'High' => ['bieg III', '#ab47bc'], 'Away' => ['away', '#9e9e9e']];
    $bands = []; $cur = null;
    for ($i = 0; $i <= $n; $i++) {
        $st = ($i < $n && isset($STG[$stage[$i] ?? ''])) ? $stage[$i] : null;
        if ($cur && ($st !== $cur['st'])) { $bands[] = ['from' => $cur['from'], 'to' => $i - 1, 'color' => $STG[$cur['st']][1], 'op' => .12, 'text' => $STG[$cur['st']][0]]; $cur = null; }
        if ($st && !$cur) $cur = ['st' => $st, 'from' => $i];
    }
    $pw = array_values(array_filter($power, fn($v) => $v !== null));
    $fl = array_values(array_filter(array_merge($supply, $exhaust), fn($v) => $v !== null));
    $m3 = fn($v) => number_format((float)$v, 0, ',', '') . ' m³/h';
?>
<div class="rkd-h" style="font-size:13px;color:#ddd;font-weight:600;margin:14px 0 0">Wymiana powietrza</div>
<?= svgchart([
    'h' => 170, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'unit' => '',
    'min' => 0, 'max' => $fl ? max(250, ceil(max($fl) * 1.15 / 50) * 50) : 250,
    'series' => [
        ['data' => $supply,  'color' => '#42a5f5', 'w' => 3 * $lw, 'name' => 'nawiew', 'fmt' => $m3],
        ['data' => $exhaust, 'color' => '#ef5350', 'w' => 3 * $lw, 'name' => 'wywiew', 'fmt' => $m3],
    ],
    'xbands' => $bands,
]) ?>
<?php
    // Power: fans (measured) + pre-heater on top (estimated), the red area = the pre-heater.
    $tot = []; $anyPre = false;
    for ($i = 0; $i < $n; $i++) {
        $tot[$i] = ($pre[$i] !== null && $power[$i] !== null) ? $power[$i] + $pre[$i] : null;
        if ($tot[$i] !== null) $anyPre = true;
    }
    // keep the red area closed: the hour before/after a heating run starts/ends on the fan line
    $t0 = $tot;   // check against the original, or the edge would spread over the whole day
    for ($i = 0; $i < $n; $i++) if ($t0[$i] === null && $power[$i] !== null && (($t0[$i - 1] ?? null) !== null || ($t0[$i + 1] ?? null) !== null)) $tot[$i] = $power[$i];
    $allW = array_values(array_filter(array_merge($power, $tot), fn($v) => $v !== null));
    $wf = fn($v) => round($v) . ' W';
    // over the peak of each heating run: its estimated power
    $preNotes = []; $run = null;
    if ($P['key']) {   // per day (week/month) or per month (year): estimated energy, over the peak point
        $grp = [];
        for ($i = 0; $i < $n; $i++) if ($pre[$i] !== null) {
            $k = $P['key']($i); $grp[$k]['wh'] = ($grp[$k]['wh'] ?? 0) + $pre[$i] * $P['hours'];
            if (!isset($grp[$k]['pk']) || $pre[$i] > $pre[$grp[$k]['pk']]) $grp[$k]['pk'] = $i;
        }
        foreach ($grp as $g) if ($g['wh'] >= 50)
            $preNotes[] = ['i' => $g['pk'], 'v' => $tot[$g['pk']], 'text' => '~' . number_format($g['wh'] / 1000, $g['wh'] >= 10000 ? 0 : 1, ',', '') . ' kWh', 'color' => '#ef5350'];
    } else for ($i = 0; $i <= $n; $i++) {
        $v = $i < $n ? $pre[$i] : null;
        if ($v !== null) { if (!$run || $v > $run['v']) $run = ['i' => $i, 'v' => $v]; continue; }
        if ($run) { $preNotes[] = ['i' => $run['i'], 'v' => $tot[$run['i']], 'text' => 'nagrzewnica ~' . round($run['v'] / 10) * 10 . ' W', 'color' => '#ef5350']; $run = null; }
    }
    $lastP = -1; foreach ($power as $i => $v) if ($v !== null) $lastP = $i;
?>
<div class="rkd-h" style="font-size:13px;color:#ddd;font-weight:600;margin:14px 0 0">Pobór prądu</div>
<?= svgchart([
    'h' => 170, 'n' => $n, 'xlabel' => $hx, 'vgrid' => $vg, 'unit' => '',
    'min' => 0, 'max' => $allW ? max(50, ceil(max($allW) * 1.15 / 10) * 10) : 50,
    'series' => [
        ['data' => $power, 'color' => '#ffb74d', 'w' => 3 * $lw, 'name' => 'rekuperator', 'fmt' => $wf],
        // label only while it is heating now (else it would name the fan value at the run's edge)
        ['data' => $tot,   'color' => '#ef5350', 'w' => 2 * $lw, 'name' => ($pre[$lastP] ?? null) !== null ? 'z nagrzewnicą' : '', 'fmt' => $wf],
    ],
    'fills' => [['lo' => 0, 'hi' => 1, 'color' => '#ef5350', 'op' => .3]],
    'xbands' => $bands,
    'notes' => $preNotes,
]) ?>
<?php
