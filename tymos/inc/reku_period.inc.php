<?php
/**
 * Okres wykresow rekuperatora (karty temps_esp i reku_fans, 2026-12-16): Dzien / Tydzien / Miesiac / Rok.
 * Jedno miejsce, ktore wie, ile punktow ma os, co jest pod osia i gdzie sa granice dni/miesiecy.
 *   daily   24 punkty godzinowe wybranego dnia
 *   weekly  168 punktow godzinowych: ostatnie 7 dni do teraz (kroczace)
 *   monthly 24 x dni biezacego miesiaca (godzinowe)
 *   yearly  365 punktow dziennych: ostatnie 12 miesiecy do dzis
 * 'bk' = wyrazenie SQL numeru punktu (dla weekly/yearly; daily/monthly licza po swojemu w kartach).
 * $back (2026-12-16, user): okres wstecz - daily o tyle dni (max 7), weekly o tyle tygodni, monthly o tyle
 * miesiecy (limity jak NAV w card_reku_flow); yearly bez przewijania. 'end' = koniec okresu (ts < end), 'sub' = podpis okresu.
 */
if (!function_exists('reku_period')) {
function reku_period(string $view, string $date = '', int $back = 0): array
{
    $back = max(0, min(['weekly' => 8, 'monthly' => 12, 'yearly' => 0][$view] ?? 7, $back));   // = NAV in card_reku_flow
    $WD = ['nd', 'pn', 'wt', 'śr', 'cz', 'pt', 'sb'];
    $MO = ['', 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
    $MOL = ['', 'styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
    switch ($view) {
        case 'weekly':
            $start = date('Y-m-d H:00:00', time() - 167 * 3600 - $back * 7 * 86400); $n = 168; $step = 3600; $lw = .7;
            $bk = "FLOOR(TIMESTAMPDIFF(SECOND, '{$start}', ts) / 3600)";
            $sub = $back ? date('d.m', strtotime($start)) . ' – ' . date('d.m', strtotime($start) + 167 * 3600) : 'ostatnie 7 dni'; break;
        case 'monthly':
            $m0 = strtotime(date('Y-m-01') . ' -' . $back . ' months');
            $start = date('Y-m-01 00:00:00', $m0); $n = (int)date('t', $m0) * 24; $step = 3600; $lw = .5;
            $bk = "(DAY(ts) - 1) * 24 + HOUR(ts)"; $sub = $MOL[(int)date('n', $m0)] . ' ' . date('Y', $m0); break;
        case 'yearly':
            $start = date('Y-m-d 00:00:00', strtotime('-364 days')); $n = 365; $step = 86400; $lw = .7;
            $bk = "DATEDIFF(DATE(ts), '" . substr($start, 0, 10) . "')"; $sub = 'ostatnie 12 miesięcy'; break;
        default:
            if ($date === '' && $back) $date = date('Y-m-d', strtotime('-' . $back . ' days'));
            $start = ($date ?: date('Y-m-d')) . ' 00:00:00'; $n = 24; $step = 3600; $lw = 1;
            $bk = 'HOUR(ts)'; $view = 'daily';
            $ago = (int)round((strtotime(date('Y-m-d')) - strtotime($start)) / 86400);
            $sub = $ago > 0 && function_exists('tym_days_ago') ? tym_days_ago($ago) . ' ' . date('d.m', strtotime($start)) : '';
    }
    $t0 = strtotime($start);
    $at = fn($i) => $step === 86400 ? strtotime('+' . $i . ' days', $t0) : $t0 + $i * $step;   // calendar days in a year
    $vg = []; $lab = [];
    for ($i = 0; $i < $n; $i++) {
        $t = $at($i);
        if ($view === 'daily') { $lab[$i] = $i; continue; }   // every hour (small font, svgchart)
        if ($view === 'yearly') {
            if ($i && date('j', $t) === '1') $vg[] = $i;
            $lab[$i] = (date('j', $t) === '15' && (int)date('n', $t) % 2) ? $MO[(int)date('n', $t)] : '';   // every 2nd month: 12 did not fit
            continue;
        }
        if ($i && date('G', $t) === '0') $vg[] = $i;
        $d = (int)date('j', $t);
        $lab[$i] = date('G', $t) !== '12' ? '' : ($view === 'weekly' ? $WD[(int)date('w', $t)] . ' ' . $d : (($d === 1 || $d % 5 === 0) ? $d : ''));
    }
    return [
        'view' => $view, 'n' => $n, 'start' => $start, 'back' => $back,
        'end' => $view === 'yearly' ? date('Y-m-d 00:00:00', strtotime('+1 day'))
               : ($view === 'monthly' ? date('Y-m-01 00:00:00', strtotime(substr($start, 0, 10) . ' +1 month')) : date('Y-m-d H:i:s', $t0 + $n * $step)), 'bk' => $bk, 'lw' => $lw, 'vg' => $vg, 'sub' => $sub,
        'hx' => fn($i) => $lab[$i] ?? '',
        'hours' => $step / 3600,                       // hours one point covers (energy = W * hours)
        // group key for per-day / per-month energy notes (daily: none — notes per heating run)
        'key' => $view === 'daily' ? null : ($view === 'yearly' ? fn($i) => date('Y-m', $at($i)) : fn($i) => date('Y-m-d', $at($i))),
        'last' => min($n - 1, (int)floor((time() - $t0) / $step)),   // past periods: the whole axis
    ];
}
}
