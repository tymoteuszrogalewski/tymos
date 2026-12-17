<?php
require_once __DIR__ . '/auth.inc.php';

/**
 * Czy karta ma wygenerowac swoja ciezka, rozwijana czesc (wykresy, duze zapytania).
 *
 * Po co: karty odswiezaja sie same co DEFAULT_REFRESH (30 s). Bez tego przelacznika
 * PHP renderowal wykresy schowane w display:none przy KAZDYM cyklu — Pi palilo CPU na
 * obrazki, ktorych nikt nie widzi. Zwiniete = brak parametru = zero generowania.
 *
 * Uzycie w karcie:
 *   <?php if (card_expanded()): ?> ...ciezkie wykresy... <?php endif; ?>
 * plus przelacznik w JS: cardToggle('<divId>')
 */
function card_expanded() {
    return !empty($_GET['expand']);
}

function scanPanels() {
    $panels = [];
    foreach (glob(__DIR__ . '/../panel_*/config.php') as $f) {
        $name = substr(basename(dirname($f)), 6);
        $cfg  = include $f;
        // `role` => 'admin': panel only for admin devices (inc/auth.inc.php). cnt.php validates the
        // panel against this list, so a kiosk asking for it directly gets "invalid panel".
        if (!empty($cfg['role']) && !tymos_can($cfg['role'])) continue;
        $cfg['_name'] = $name;
        $panels[$name] = $cfg;
    }
    uasort($panels, fn($a,$b) => ($a['order']??99) - ($b['order']??99));
    return $panels;
}

function scanTabs($panel) {
    $tabs = [];
    $base = __DIR__ . "/../panel_{$panel}";
    foreach (glob("{$base}/tab_*/") as $d) {
        $name = substr(basename($d), 4);
        $cfg  = [];
        $cfgFile = "{$d}config.php";
        if (file_exists($cfgFile)) $cfg = include $cfgFile;
        // `title` = pelna nazwa. Etykiety zakladek to od 2026-08-30 same ikony, wiec nazwa musi
        // gdzies zostac — trafia w atrybut title (kursor) i aria-label (czytnik).
        $tabs[] = ['name'=>$name, 'label'=>$cfg['label']??$name, 'title'=>$cfg['title']??($cfg['label']??$name), 'order'=>$cfg['order']??99];
    }
    usort($tabs, fn($a,$b) => $a['order'] - $b['order']);
    return $tabs;
}

function scanCards($panel, $tab) {
    $cards = [];
    $base  = __DIR__ . "/../panel_{$panel}/tab_{$tab}";
    foreach (glob("{$base}/card_*.inc.php") as $f) {
        $cards[] = substr(basename($f, '.inc.php'), 5);
    }
    return $cards;
}

/**
 * Layout answer for one panel/tab — the JSON cnt.php returns without `card=`.
 * Shared with ui.php, which embeds the default panel's answer in the page so the first screen
 * does not wait for an extra round trip (matters over VPN). `$tab` must already be validated.
 */
function panelLayoutData(string $panel, string $tab, array $tabs): array {
    $layout    = [];
    $indexFile = __DIR__ . "/../panel_{$panel}/tab_{$tab}/index.inc.php";
    if (file_exists($indexFile)) $layout = include $indexFile;
    return ['panel' => $panel, 'tab' => $tab, 'tabs' => $tabs, 'layout' => $layout];
}

/** Default tab of a panel (config `default_tab`, else the first tab). */
function panelDefaultTab(array $panelCfg, array $tabs): string {
    $valid = array_column($tabs, 'name');
    return $panelCfg['default_tab'] ?? ($valid[0] ?? '');
}

/**
 * State for a card's first paint, computed in the same request instead of a separate
 * api.php?action=... call right after the card arrives (one round trip less over VPN; buttons
 * show the right state immediately). Runs api/<action>.inc.php in-process and returns its decoded
 * JSON, or null — the card then simply falls back to its normal first poll.
 * Only for DB-only state endpoints without exit/header side effects (klimat_state, termostat_state);
 * NOT for ones that talk to devices on the network (hifi_state would delay the whole card).
 */
function card_initial_state(string $action, array $get = []): ?array {
    global $db;
    static $memo = [];
    $key = $action . '?' . http_build_query($get);
    if (array_key_exists($key, $memo)) return $memo[$key];
    $file = __DIR__ . "/../api/{$action}.inc.php";
    if (!$db || !is_file($file)) return $memo[$key] = null;
    $saved = $_GET;
    $_GET  = $get + $_GET;
    ob_start();
    try {
        include $file;   // each (action, params) runs once per request ($memo), so helper functions are declared once
    } catch (Throwable $e) {
        // the card still works through its normal poll
    } finally {
        $out  = ob_get_clean();
        $_GET = $saved;
    }
    $d = json_decode((string)$out, true);
    return $memo[$key] = (is_array($d) ? $d : null);
}
