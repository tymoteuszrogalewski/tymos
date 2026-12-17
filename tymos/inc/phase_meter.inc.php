<?php
/**
 * inc/phase_meter.inc.php — ktory miernik 3-fazowy zasila wykresy per faza.
 *
 * Historia BleBox Pstryk zostaje w device300/301/302 (L1/L2/L3). Shelly 3EM-63 (caly dom, bez
 * ladowarek EV) dostaje wlasne device<ID>. Przelaczenie = dwa wpisy w `settings`:
 *   phase_meter_shelly  = "ID_L1,ID_L2,ID_L3"  (device id Shelly)
 *   phase_meter_cutover = "YYYY-MM-DD"         (od tego dnia wykresy czytaja Shelly)
 * Bez nich (albo przed data) — Pstryk. Dni sprzed przelaczenia zawsze z Pstryka.
 */

function pm_settings($db): array
{
    static $cache = null;
    if ($cache !== null) return $cache;
    $cache = ['ids' => null, 'cutover' => null];
    if (!$db) return $cache;
    $res = $db->query("SELECT k, v FROM settings WHERE k IN ('phase_meter_shelly','phase_meter_cutover')");
    if ($res) while ($r = $res->fetch_assoc()) {
        if ($r['k'] === 'phase_meter_shelly' && preg_match('/^\d+,\d+,\d+$/', trim($r['v']))) {
            $cache['ids'] = array_map('intval', explode(',', trim($r['v'])));
        } elseif ($r['k'] === 'phase_meter_cutover' && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($r['v']))) {
            $cache['cutover'] = strtotime(trim($r['v']) . ' 00:00:00');
        }
    }
    return $cache;
}

/** Tabele [L1, L2, L3] dla okresu zaczynajacego sie o $ts (UNIX). */
function pm_phase_tables($db, int $ts): array
{
    $s = pm_settings($db);
    if ($s['ids'] && $s['cutover'] && $ts >= $s['cutover']) {
        return ['device' . $s['ids'][0], 'device' . $s['ids'][1], 'device' . $s['ids'][2]];
    }
    return ['device300', 'device301', 'device302'];
}

/**
 * Zapytanie obejmujace okres, w ktorym mogla nastapic zmiana miernika (miesiac, rok).
 * W $sql: #T1# #T2# #T3# (tabele L1/L2/L3 jako aliasy d300/d301/d302) i #SEG# (warunek na d300.ts).
 * Odpala zapytanie osobno dla Pstryka (przed cutover) i Shelly (od cutover) i skleja wiersze.
 * Cutover jest o polnocy, wiec grupy dzienne/godzinowe nigdy nie przechodza przez granice.
 */
function pm_query_rows($db, string $sql): array
{
    $s = pm_settings($db);
    $segs = [[['device300', 'device301', 'device302'], '1=1']];
    if ($s['ids'] && $s['cutover']) {
        $cut = date('Y-m-d H:i:s', $s['cutover']);
        $segs = [
            [['device300', 'device301', 'device302'], "d300.ts < '{$cut}'"],
            [['device' . $s['ids'][0], 'device' . $s['ids'][1], 'device' . $s['ids'][2]], "d300.ts >= '{$cut}'"],
        ];
    }
    $rows = [];
    foreach ($segs as [$t, $cond]) {
        $q = str_replace(['#T1#', '#T2#', '#T3#', '#SEG#'], [$t[0], $t[1], $t[2], $cond], $sql);
        $res = $db->query($q);
        if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
    }
    return $rows;
}
