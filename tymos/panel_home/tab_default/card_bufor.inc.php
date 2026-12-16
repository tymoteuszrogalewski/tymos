<?php
require_once __DIR__ . '/../../inc/svgchart.inc.php';

$daysBack = max(0, min(7, (int)($_GET['days_back'] ?? 0)));
$isToday  = ($daysBack === 0);
$today    = date('Y-m-d');

// Punkt odniesienia: dzien przesuniety o $daysBack, dane az do teraz
$refDate = date('Y-m-d', time() - $daysBack * 86400);
$refTs   = time();
$refSql  = date('Y-m-d H:i:s', $refTs);
$preHours = 8;
$totalHours = $preHours + 24 + 12; // 44h
$startTs  = strtotime($refDate . ' 00:00:00') - $preHours * 3600;
$startSql = date('Y-m-d H:i:s', $startTs);

// Tytuł
$title = 'Bufor AI';
if (!$isToday) {
    $dateParam = date('Y-m-d', $refTs);
    $diff = $daysBack;
    $rel = tym_days_ago($diff);
    $title .= ' · ' . $rel . ' ' . date('d.m', $refTs);
}


// Prog grzalki z settings
$sRes2 = $db->query("SELECT v FROM settings WHERE k='pellet_prog_grzalki' LIMIT 1");
$prog_grzalki = ($sRes2 && ($sRow2 = $sRes2->fetch_assoc())) ? (float)$sRow2['v'] : 0.42;

// Zapytanie 1: bufor_temp — od północy dnia ref
//
// MAPOWANIE GRZALEK (potwierdzone 2026-08-17 na fakcie: dev3 stalo 0 W przez ~31 h z wywalonym STB,
// a temp gora 68,8 vs dol 53,4 przy pracujacym dev1):
//   bufor_ai.power1 = device3 = "Bufor Grzałka 1" = DOLNA
//   bufor_ai.power2 = device1 = "Bufor Grzałka 2" = GÓRNA
// Wczesniej legenda tego wykresu miala to ODWROTNIE. Kolory jak temperatury: gora czerwona, dol pomaranczowa.
// Geometria (user, 2026-08-17): "dol" = dziura na samym dole bufora, "gora" = dziura wyzej i w bok,
// realnie tylko ~15-20 cm wyzej. Czujniki: dev11 na dole bufora, dev12 u gory w tulei czujnikowej.
$res = $db->query("
    SELECT
        DATE(ts) AS d,
        HOUR(ts) AS h,
        FLOOR(MINUTE(ts) / 5) AS q,
        AVG(temp) AS temp,
        AVG(temp_dol) AS temp_dol,
        MAX(target_temp) AS target_temp,
        MAX(CASE WHEN decision = 1  THEN 1 ELSE 0 END) AS grzej_flag,
        MAX(CASE WHEN decision = -1 THEN 1 ELSE 0 END) AS czekaj_short_flag,
        MAX(CASE WHEN decision IN (-2, -3) THEN 1 ELSE 0 END) AS czekaj_long_flag,
        MAX(pralka)      AS pralka,
        MAX(zmywarka)    AS zmywarka,
        MAX(zmywarka_zawor) AS zmywarka_zawor,
        MAX(nagrzewnica) AS nagrzewnica,
        MAX(podlogowka)  AS podlogowka,
        MAX(prysznic)    AS prysznic,
        MAX(CASE WHEN power2 > 50 THEN 1 ELSE 0 END) AS grzalka_gora,
        MAX(CASE WHEN power1 > 50 THEN 1 ELSE 0 END) AS grzalka_dol
    FROM bufor_ai
    WHERE ts >= '$startSql'
      AND ts <= '$refSql'
    GROUP BY DATE(ts), HOUR(ts), FLOOR(MINUTE(ts) / 5)
    ORDER BY d ASC, h ASC, q ASC
");
$rows = [];
while ($r = $res->fetch_assoc()) $rows[] = $r;

// Zapytanie 2: ceny — today + tomorrow (36h)
$endPriceSql = date('Y-m-d H:i:s', $startTs + $totalHours * 3600);
$pres = $db->query("
    SELECT DATE_FORMAT(ts, '%Y-%m-%d') AS d, HOUR(ts) AS h, full_price_pstryk AS price, continuous_tge AS cont
    FROM energa
    WHERE ts >= '$startSql'
      AND ts <  '$endPriceSql'
    ORDER BY ts ASC
");
$price_map = []; $cont_map = [];
while ($pr = $pres->fetch_assoc()) {
    $key = $pr['d'] . ' ' . (int)$pr['h'];
    $price_map[$key] = ($pr['price'] !== null) ? (float)$pr['price'] : null;
    $cont_map[$key]  = ($pr['cont']  !== null) ? (float)$pr['cont']  : null;
}

// Indeksuj bufor_ai po d/h/q
$ai_map = [];
foreach ($rows as $r) {
    $key = $r['d'] . ' ' . (int)$r['h'] . ' ' . (int)$r['q'];
    $ai_map[$key] = $r;
}

// Buduj pelna siatke: today 0-23 + 12h jutra = 36 godzin * 4 kwarty
$cats = []; $temp = []; $temp_dol = []; $target = []; $price = []; $cont = []; $prog_line = [];
$grzej = []; $czekaj_s = []; $czekaj_l = []; $nagr = []; $podl = []; $pral = []; $zmyw = []; $zmyw_zS = []; $zmyw_zD = []; $prysz = []; $grzGora = []; $grzDol = [];
$future = [];
$nowSlot = (int)((time() - $startTs) / 300);

$tz = new DateTimeZone(date_default_timezone_get());
$slot_dt = new DateTime(date('Y-m-d H:i:s', $startTs), $tz);

for ($slot = 0; $slot < $totalHours * 12; $slot++) {
    $fd = $slot_dt->format('Y-m-d');
    $fh = (int)$slot_dt->format('G');
    $fq = (int)floor((int)$slot_dt->format('i') / 5);
    $key = $fd . ' ' . $fh . ' ' . $fq;

    // Label: godzina przy q=0
    if ($fq === 0) {
        if ($fh === 0 && $fd === $refDate) {
            $cats[] = '0';  // polnoc dzis
        } elseif ($fh === 0 && $fd > $refDate) {
            $cats[] = '+0'; // polnoc jutro
        } else {
            $cats[] = (string)$fh;
        }
    } else {
        $cats[] = '';
    }

    if (isset($ai_map[$key])) {
        $r = $ai_map[$key];
        $temp[]     = round((float)$r['temp'], 1);
        $temp_dol[] = ($r['temp_dol'] !== null) ? round((float)$r['temp_dol'], 1) : null;
        $target[]   = ($r['target_temp'] > 0) ? (float)$r['target_temp'] : null;
        $grzej[]     = $r['grzej_flag']  ? 100.0 : null;
        $czekaj_s[]  = $r['czekaj_short_flag'] ? 100.0 : null;
        $czekaj_l[]  = $r['czekaj_long_flag'] ? 100.0 : null;
        $podl[]      = $r['podlogowka']  ? 5.0  : null;
        $nagr[]      = $r['nagrzewnica'] ? 10.0 : null;
        $pral[]      = $r['pralka']      ? 25.0 : null;
        $zmyw[]      = $r['zmywarka']    ? 35.0 : null;
        // Zawor: solid=HOT(OPEN), dashed=COLD(CLOSE) — na wysokosci zmywarki
        $zmyw_zS[]   = (isset($r['zmywarka_zawor']) && $r['zmywarka_zawor']) ? 35.0 : null;
        $zmyw_zD[]   = (isset($r['zmywarka_zawor']) && !$r['zmywarka_zawor']) ? 35.0 : null;
        $prysz[]     = $r['prysznic']    ? 45.0 : null;
        $grzGora[]   = $r['grzalka_gora'] ? 3.0 : null;
        $grzDol[]    = $r['grzalka_dol']  ? 2.0 : null;
    } else {
        $temp[]   = null; $temp_dol[] = null; $target[] = null;
        $grzej[]  = null; $czekaj_s[] = null; $czekaj_l[] = null; $nagr[] = null;
        $podl[]   = null; $pral[]   = null; $zmyw[] = null; $zmyw_zS[] = null; $zmyw_zD[] = null; $prysz[] = null;
        $grzGora[] = null; $grzDol[] = null;
    }

    $price[]     = $price_map[$fd . ' ' . $fh] ?? null;
    $cont[]      = $cont_map[$fd . ' ' . $fh] ?? null;
    $prog_line[] = $prog_grzalki;
    $future[]    = ($isToday && $slot >= $nowSlot) ? 100.0 : null;

    $slot_dt->modify('+5 minutes');
}

// Zakresy Y
$temp_vals  = array_filter(array_merge($temp, $temp_dol, $target), fn($v) => $v !== null);
$y0_min = count($temp_vals) ? (int)floor(min($temp_vals)) : 40;
$y0_max = count($temp_vals) ? (int)ceil(max($temp_vals))  : 80;

$price_vals = array_filter($price, fn($v) => $v !== null);
$y1_min = count($price_vals) ? round(min(min($price_vals), $prog_grzalki) - 0.15, 2) : 0.0;
$y1_max = count($price_vals) ? max($price_vals) : 2.0;


// 2026-12-16 (user): zamiast jednego wykresu z 17 pozycjami legendy — trzy male, czytelne bez legendy
// (inc/svgchart.inc.php): temperatury bufora z paskami grzalek, cena z paskami decyzji, odbiory ciepla.
$N = count($cats);
$WD = ['nd', 'pn', 'wt', 'śr', 'cz', 'pt', 'sb'];
$lab = []; $vg = []; $tk = [];
for ($i = 0; $i < $N; $i++) {
    $t = $startTs + $i * 300;   // 5-min slots from $startTs (DST day: off by an hour at most)
    $h = (int)date('G', $t); $m = (int)date('i', $t);
    if ($m !== 0) { $lab[$i] = ''; continue; }
    if ($h === 0 && $i) $vg[] = $i;
    $tk[] = $i;   // every full hour: a small tick (labels are every 4 h)
    $lab[$i] = $h === 0 ? $WD[(int)date('w', $t)] : ($h % 2 ? '' : $h);   // 44 h: every 2nd hour fits
}
$hx = fn($i) => $lab[$i] ?? '';
$on = fn(array $a) => array_map(fn($v) => $v !== null, $a);
$pl = fn($v, $d = 1) => number_format((float)$v, $d, ',', '');
$deg = fn($v) => $pl($v) . '°C';
$zl  = fn($v) => $pl($v, 2) . ' zł';
$now = $isToday ? min($N - 1, max(0, $nowSlot)) : null;
$common = ['n' => $N, 'xlabel' => $hx, 'vgrid' => $vg, 'ticks' => $tk];   // "now" not marked (user 16.12)
?>
<style>.bf-h{font-size:13px;color:#ddd;font-weight:600;margin:12px 0 0}.bf-h:first-of-type{margin-top:0}
.bf-nav{display:flex;gap:6px;justify-content:center;align-items:center;margin:0 0 6px}
.bf-nb{background:#2a2a2a;border:none;border-radius:6px;color:#cfe3ff;cursor:pointer;padding:4px 12px;font-size:12px;-webkit-tap-highlight-color:transparent}
.bf-nb:disabled{opacity:.3;cursor:default}
.bf-nd{min-width:110px;text-align:center;font-size:12px;color:#aaa}.bf-nav+.bf-h{margin-top:0}</style>
<?php // ±24 h within the 8-day swipe list of card_temps (window.tcBuforGo); swipe still works ?>
<div class="bf-nav">
  <button class="bf-nb" <?= $daysBack >= 7 ? 'disabled' : '' ?> onclick="window.tcBuforGo && tcBuforGo(<?= $daysBack + 1 ?>)">−24 h</button>
  <span class="bf-nd"><?= $isToday ? 'Dziś' : htmlspecialchars(tym_days_ago($daysBack) . ' · ' . date('d.m', strtotime($refDate))) ?></span>
  <button class="bf-nb" <?= $isToday ? 'disabled' : '' ?> onclick="window.tcBuforGo && tcBuforGo(<?= $daysBack - 1 ?>)">+24 h</button>
</div>
<div class="bf-h">Bufor</div>
<?= svgchart($common + [
    'h' => 250, 'unit' => '°', 'min_span' => 12,
    'series' => [
        ['data' => $target,   'color' => '#b0bec5', 'w' => 1.2, 'name' => 'cel',  'fmt' => $deg, 'area' => .13],
        ['data' => $temp,     'color' => '#f44336', 'w' => 2.2, 'name' => 'góra', 'fmt' => $deg],
        ['data' => $temp_dol, 'color' => '#ff9800', 'w' => 2.2, 'name' => 'dół',  'fmt' => $deg],
    ],
    'strips' => [
        ['label' => 'grzałka góra', 'color' => '#f44336', 'on' => $on($grzGora)],
        ['label' => 'grzałka dół',  'color' => '#ff9800', 'on' => $on($grzDol)],
    ],
]) ?>
<div class="bf-h">Cena prądu</div>
<?= svgchart($common + [
    'h' => 270, 'dec' => 2, 'min_span' => .6,
    'series' => [
        ['data' => $prog_line, 'color' => '#42a5f5', 'w' => 1.2, 'name' => 'próg grzałki', 'fmt' => $zl, 'faint' => true, 'dash' => '6 5'],
        ['data' => array_fill(0, $N, 0.40), 'color' => '#ff9800', 'w' => 1.2, 'name' => 'próg zaworu', 'fmt' => $zl, 'faint' => true, 'dash' => '6 5'],
        ['data' => $price, 'color' => '#64b5f6', 'w' => 2.4, 'name' => 'cena', 'fmt' => $zl],
    ],
    'strips' => [
        ['label' => 'grzej',        'color' => '#4caf50', 'on' => $on($grzej)],
        ['label' => 'czekaj',       'color' => '#e65100', 'on' => $on($czekaj_s)],
        ['label' => 'czekaj długo', 'color' => '#fdd835', 'on' => $on($czekaj_l)],
    ],
]) ?>
<div class="bf-h">Odbiory ciepła</div>
<?= svgchart($common + [
    'h' => 155,   // 5 strip rows only: (12 + 26 + 5 x 17) / 0.8
    'strips' => [
        ['label' => 'prysznic',    'color' => '#42a5f5', 'on' => $on($prysz)],
        ['label' => 'zmywarka',    'color' => '#ab47bc', 'on' => $on($zmyw)],
        ['label' => 'pralka',      'color' => '#66bb6a', 'on' => $on($pral)],
        ['label' => 'nagrzewnica', 'color' => '#f44336', 'on' => $on($nagr)],
        ['label' => 'podłogówka',  'color' => '#ec407a', 'on' => $on($podl)],
    ],
]) ?>
<details style="margin: 8px 0 0 0; background: rgba(255,255,255,0.035); border: 1px solid rgba(255,255,255,0.06); border-radius: 4px;">
  <summary style="cursor: pointer; padding: 8px 14px; font-size: 13px; opacity: 0.7; user-select: none; list-style: none;">
    <span style="display: inline-block; width: 10px; transition: transform 0.15s;">▶</span>
    Filozofia bufora — decision co 5 min, prog = settings.pellet_prog_grzalki (obecnie <?= number_format($prog_grzalki, 2) ?> PLN)
  </summary>
<pre style="font-family: monospace; font-size: 13px; line-height: 1.5; opacity: 0.75; padding: 4px 20px 14px 20px; margin: 0; white-space: pre-wrap;">
1. FLOOR 50°C        bufor &lt; 50°C    →  grzej zawsze (niezaleznie od ceny)
2. TARGET wg ceny    cena &lt; 0        →  70°C
                     cena &lt; 0.25     →  65°C
                     cena &lt; prog     →  60°C
                     cena &gt;= prog    →  50°C
3. LOOKAHEAD 12h     min12h &lt; -0.10  →  czekaj na dolek (target 50)
                     piec OFF: aktywne tez gdy curCost - min12h &gt;= 0.20
4. SLIDING WINDOW    bufor &gt;= 50°C, czas nagrzewania N=ceil((target-bufor)/13°C/h)
                     znajdz N kolejnych godzin o min sumie cen do 5h naprzod
                     jesli okno zaczyna sie pozniej i zysk &gt;= 0.05*N PLN  →  decision -1
5. PIEC OFF dolek    target 50 → 60 gdy curCost ~ min8h (delta &lt;= 0.05)
6. STOP              bufor &gt;= target  →  decision 0 (tanio) lub -3 (drogo)

DECISION:     1 = Grzej         (zielony)
             -1 = Czekaj krotko (pomaranczowy)
          -2/-3 = Czekaj dlugo  (zolty)
              0 = Stop
PREDKOSC: ~6.5°C/h per  grzalka 3kW
           ~13°C/h obie grzalki 6kW
</pre>
</details>
<style>
  details[open] > summary > span:first-child { transform: rotate(90deg); }
  summary::-webkit-details-marker { display: none; }
</style>
