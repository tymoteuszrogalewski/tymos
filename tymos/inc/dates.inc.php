<?php
/**
 * inc/dates.inc.php — Polish month names and "N days ago" labels shared by the chart cards.
 * Loaded by cnt.php (every card) and inc/device_chart.inc.php.
 */
const MONTHS_PL = ['01'=>'sty','02'=>'lut','03'=>'mar','04'=>'kwi','05'=>'maj','06'=>'cze',
                   '07'=>'lip','08'=>'sie','09'=>'wrz','10'=>'paź','11'=>'lis','12'=>'gru'];
const MONTHS_PL_LONG = ['01'=>'Styczeń','02'=>'Luty','03'=>'Marzec','04'=>'Kwiecień','05'=>'Maj','06'=>'Czerwiec',
                        '07'=>'Lipiec','08'=>'Sierpień','09'=>'Wrzesień','10'=>'Październik','11'=>'Listopad','12'=>'Grudzień'];

// 1 -> "Wczoraj", 2 -> "Przedwczoraj", N -> "N dni temu"
function tym_days_ago(int $days): string {
    if ($days === 1) return 'Wczoraj';
    if ($days === 2) return 'Przedwczoraj';
    return $days . ' dni temu';
}
