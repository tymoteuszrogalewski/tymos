<?php
header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');
header('Last-Modified: ' . gmdate('D, d M Y H:i:s') . ' GMT');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');

require_once __DIR__ . '/inc/panels.inc.php';
require_once __DIR__ . '/inc/db.inc.php';
require_once __DIR__ . '/inc/dates.inc.php';

function jsonErr($msg, $code = 400) {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['error' => $msg]);
    exit;
}

// --- walidacja panel ---
$panels    = scanPanels();
$panel     = $_GET['panel'] ?? '';
if (!isset($panels[$panel])) jsonErr('invalid panel');

$panelCfg  = $panels[$panel];

// --- walidacja tab ---
$tabs      = scanTabs($panel);
$validTabs = array_column($tabs, 'name');
$defaultTab = panelDefaultTab($panelCfg, $tabs);
$tab       = $_GET['tab'] ?? $defaultTab;
if (!in_array($tab, $validTabs, true)) $tab = $defaultTab;

// --- żądanie karty ---
$card = $_GET['card'] ?? '';
if ($card !== '') {
    $validCards = scanCards($panel, $tab);
    if (!in_array($card, $validCards, true)) jsonErr('invalid card');

    $cardFile = __DIR__ . "/panel_{$panel}/tab_{$tab}/card_{$card}.inc.php";

    // No DB connection: cards that query it would die with a fatal error. 503 lets loadCard
    // show "Blad ladowania" and retry on its own (cards that never touch $db still render).
    if ($db === null && strpos(file_get_contents($cardFile), '$db') !== false) {
        http_response_code(503);
        exit;
    }
    header('Content-Type: text/html; charset=UTF-8');
    include $cardFile;
    exit;
}

// --- żądanie layoutu (brak card=) ---
header('Content-Type: application/json; charset=UTF-8');
echo json_encode(panelLayoutData($panel, $tab, $tabs));
