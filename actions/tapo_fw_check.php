#!/usr/bin/env php
<?php
/**
 * tapo_fw_check.php - weekly: is new firmware waiting for the Tapo cameras?
 * Runs utils/tapo_fw_check.py (local API, read-only) and sends Telegram "Wazne" when:
 *   - a camera has new firmware (repeated every week until updated, with the date it was first seen),
 *   - a camera could not be checked (login/API broken - an early warning that the local API stopped working),
 *   - auto-upgrade got switched back ON on a camera (it must stay OFF).
 * Nothing to report = no message.
 * Update policy: wait 1-2 weeks after a release, update Basen first, check TymOS, then Parking.
 * Schedule: GUI action "system_tapo_fw_check", cron Wednesday 14:00 (daytime on purpose).
 */

require_once __DIR__ . '/lib/_log.inc.php';

const STATE = '/var/lib/tymos/tapo_fw_seen.json';   // version => date first seen, per camera

function tg_send_wazne($msg) {
    $proc = popen('php /opt/tymos/actions/telegram_send.php > /dev/null 2>&1', 'w');
    if ($proc) {
        fwrite($proc, json_encode(['type' => 'text', 'msg' => $msg, 'chat' => 'alert']));
        pclose($proc);
    }
}

$out = [];
exec('timeout 180 python3 /opt/tymos/utils/tapo_fw_check.py 2>&1', $out, $rc);

$state = is_file(STATE) ? (json_decode((string)file_get_contents(STATE), true) ?: []) : [];
$newState = [];
$lines = [];

foreach ($out as $line) {
    $r = json_decode($line, true);
    if (!is_array($r)) {
        tymos_log('WARN', 'tapo_fw_check: ' . substr($line, 0, 200));
        continue;
    }
    $cam = htmlspecialchars($r['cam'] ?? '?');
    if (isset($r['error'])) {
        $lines[] = "⚠️ {$cam}: nie udalo sie sprawdzic (" . htmlspecialchars($r['error']) . ')';
        continue;
    }
    if (($r['auto_upgrade'] ?? '') === 'on') {
        $lines[] = "⚠️ {$cam}: automatyczna aktualizacja znowu WLACZONA (ma byc wylaczona)";
    }
    if (!empty($r['available'])) {
        $key = $r['cam'] . '|' . $r['latest'];
        $since = $state[$key] ?? date('Y-m-d');
        $newState[$key] = $since;
        $days = (int)floor((time() - strtotime($since)) / 86400);
        $wait = $days >= 7 ? "czeka {$days} dni - mozna aktualizowac" : 'nowa - odczekaj 1-2 tyg.';
        $lines[] = "📷 {$cam} ({$r['model']}): " . htmlspecialchars($r['current']) . ' → <b>'
                 . htmlspecialchars($r['latest']) . "</b> ({$wait})";
    }
}
if (!$out) $lines[] = "⚠️ sprawdzanie nie zwrocilo wyniku (rc={$rc})";

@mkdir(dirname(STATE), 0700, true);
file_put_contents(STATE, json_encode($newState));

if ($lines) {
    $msg = "Kamery Tapo - aktualizacje oprogramowania:\n" . implode("\n", $lines)
         . "\n\nKolejnosc: najpierw Basen, sprawdzic TymOS, potem Parking.";
    tymos_log('INFO', 'tapo_fw_check: ' . strip_tags(implode(' | ', $lines)));
    tg_send_wazne($msg);
}
