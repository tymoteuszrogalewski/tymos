<?php
require_once __DIR__ . '/../../inc/chart.inc.php';
require_once __DIR__ . '/../../inc/phase_meter.inc.php';

$view  = $_GET['view'] ?? 'daily';
$today = date('Y-m-d');

$cats = []; $al1=[]; $al2=[]; $al3=[]; $ml1=[]; $ml2=[]; $ml3=[];
$ann  = [];
$title = 'Napięcie · L1/L2/L3';

if ($view === 'daily') {
    $dateParam = (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date']))
                 ? $_GET['date'] : $today;
    if ($dateParam > $today) $dateParam = $today;
    $isToday = ($dateParam === $today);
    [$pmT1, $pmT2, $pmT3] = pm_phase_tables($db ?? null, (int)strtotime($dateParam . ' 00:00:00'));

    if (!$isToday) {
        $diff = (int)round((strtotime($today) - strtotime($dateParam)) / 86400);
        $rel = tym_days_ago($diff);
        $title .= ' · ' . htmlspecialchars($rel) . ' ' . date('d.m', strtotime($dateParam));
    }

    // pre-fill 288 slots (24h * 12 per hour, every 5 min)
    $cats = []; $al1 = []; $al2 = []; $al3 = []; $ml1 = []; $ml2 = []; $ml3 = [];
    for ($s = 0; $s < 288; $s++) {
        $hh = intdiv($s, 12);
        $mm = ($s % 12) * 5;
        $cats[] = ($mm === 0) ? (string)$hh : '';
        $al1[] = null; $al2[] = null; $al3[] = null;
        $ml1[] = null; $ml2[] = null; $ml3[] = null;
    }

    if ($db) {
        $res = $db->query("
            SELECT DATE_FORMAT(d300.ts, '%H') AS h, DATE_FORMAT(d300.ts, '%i') AS m,
                   ROUND(d300.voltage, 1) AS al1,
                   ROUND(d301.voltage, 1) AS al2,
                   ROUND(d302.voltage, 1) AS al3,
                   ROUND(d300.voltage, 1) AS ml1,
                   ROUND(d301.voltage, 1) AS ml2,
                   ROUND(d302.voltage, 1) AS ml3
            FROM {$pmT1} d300 LEFT JOIN {$pmT2} d301 ON d301.ts=d300.ts LEFT JOIN {$pmT3} d302 ON d302.ts=d300.ts
            WHERE DATE(d300.ts) = '$dateParam'
            ORDER BY d300.ts ASC
        ");
        while ($r = $res->fetch_assoc()) {
            $idx = (int)$r['h'] * 12 + intdiv((int)$r['m'], 5);
            $al1[$idx] = $r['al1'] !== null ? (float)$r['al1'] : null;
            $al2[$idx] = $r['al2'] !== null ? (float)$r['al2'] : null;
            $al3[$idx] = $r['al3'] !== null ? (float)$r['al3'] : null;
            $ml1[$idx] = $r['ml1'] !== null ? (float)$r['ml1'] : null;
            $ml2[$idx] = $r['ml2'] !== null ? (float)$r['ml2'] : null;
            $ml3[$idx] = $r['ml3'] !== null ? (float)$r['ml3'] : null;
        }
        
    }

} elseif ($view === 'monthly') {
    $title = 'Napięcie · miesiąc · L1/L2/L3';
    $daysInMonth = (int)date('t');
    $totalBuckets = $daysInMonth * 24;
    $cats = []; $al1 = []; $al2 = []; $al3 = []; $ml1 = []; $ml2 = []; $ml3 = [];
    for ($b = 0; $b < $totalBuckets; $b++) {
        $day = intdiv($b, 24) + 1;
        $cats[] = ($b % 24 === 0) ? (string)$day : '';
        $al1[] = null; $al2[] = null; $al3[] = null;
        $ml1[] = null; $ml2[] = null; $ml3[] = null;
    }
    if ($db) {
        foreach (pm_query_rows($db, "
            SELECT DAY(d300.ts) AS d, HOUR(d300.ts) AS h,
                   ROUND(AVG(d300.voltage), 1) AS al1, ROUND(MAX(d300.voltage), 1) AS ml1,
                   ROUND(AVG(d301.voltage), 1) AS al2, ROUND(MAX(d301.voltage), 1) AS ml2,
                   ROUND(AVG(d302.voltage), 1) AS al3, ROUND(MAX(d302.voltage), 1) AS ml3
            FROM #T1# d300 LEFT JOIN #T2# d301 ON d301.ts=d300.ts LEFT JOIN #T3# d302 ON d302.ts=d300.ts
            WHERE DATE_FORMAT(d300.ts, '%Y-%m') = DATE_FORMAT(NOW(), '%Y-%m') AND #SEG#
            GROUP BY DAY(d300.ts), HOUR(d300.ts)
            ORDER BY DAY(d300.ts), HOUR(d300.ts)
        ") as $r) {
            $idx = ((int)$r['d'] - 1) * 24 + (int)$r['h'];
            $al1[$idx] = (float)$r['al1']; $ml1[$idx] = (float)$r['ml1'];
            $al2[$idx] = (float)$r['al2']; $ml2[$idx] = (float)$r['ml2'];
            $al3[$idx] = (float)$r['al3']; $ml3[$idx] = (float)$r['ml3'];
        }
        
    }

} else { // yearly
    $title = 'Napięcie · rok · L1/L2/L3';
    $months_pl = MONTHS_PL;
    if ($db) {
        $prevMo = null;
        foreach (pm_query_rows($db, "
            SELECT DATE(d300.ts) AS bucket,
                   DATE_FORMAT(d300.ts, '%m') AS mo,
                   ROUND(AVG(d300.voltage), 1) AS al1, ROUND(MAX(d300.voltage), 1) AS ml1,
                   ROUND(AVG(d301.voltage), 1) AS al2, ROUND(MAX(d301.voltage), 1) AS ml2,
                   ROUND(AVG(d302.voltage), 1) AS al3, ROUND(MAX(d302.voltage), 1) AS ml3
            FROM #T1# d300 LEFT JOIN #T2# d301 ON d301.ts=d300.ts LEFT JOIN #T3# d302 ON d302.ts=d300.ts
            WHERE d300.ts >= NOW() - INTERVAL 365 DAY AND #SEG#
            GROUP BY DATE(d300.ts)
            ORDER BY bucket ASC
        ") as $r) {
            $mo = $r['mo'];
            $c  = $months_pl[$mo] ?? $mo;
            $cats[] = $c;
            $al1[] = (float)$r['al1']; $ml1[] = (float)$r['ml1'];
            $al2[] = (float)$r['al2']; $ml2[] = (float)$r['ml2'];
            $al3[] = (float)$r['al3']; $ml3[] = (float)$r['ml3'];
            if ($mo !== $prevMo && $prevMo !== null) $ann[] = ['x' => $c, 'color' => '#444455'];
            $prevMo = $mo;
        }
        
    }
}
?>
<div class="card-title"><?= $title ?></div>
<?= chart_render([
    'width'       => 800,
    'categories'  => $cats,
    'annotations' => $ann,
    'yaxis'       => [['color' => '#9a9a9a', 'decimals' => 0, 'tight' => true, 'oy_label_below' => ['text' => 'V', 'color' => '#9a9a9a']]],
    'series'      => [
        ['type'=>'line','data'=>$al1,'color'=>'#ff9999','null_gap'=>true,'line_width'=>1],
        ['type'=>'line','data'=>$al2,'color'=>'#99dd99','null_gap'=>true,'line_width'=>1],
        ['type'=>'line','data'=>$al3,'color'=>'#9999ee','null_gap'=>true,'line_width'=>1],
        ['type'=>'line','data'=>$ml1,'color'=>'#e74c3c','dash'=>4,'null_gap'=>true,'line_width'=>1],
        ['type'=>'line','data'=>$ml2,'color'=>'#27ae60','dash'=>4,'null_gap'=>true,'line_width'=>1],
        ['type'=>'line','data'=>$ml3,'color'=>'#3498db','dash'=>4,'null_gap'=>true,'line_width'=>1],
    ],
]) ?>
