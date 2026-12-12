#!/usr/bin/env php
<?php
/**
 * backup_pull_check.php — czy laptop i cvm pobieraja backupy TymOS.
 * Mac (~/Library/Scripts/tymos_pull.sh) po udanym rsync zapisuje na Pi `/opt/tymos/backup/.last_pull`
 * z nazwa najnowszego pobranego archiwum (tymos-RRRR-MM-DD.tar.gz).
 * Najnowszy pobrany backup starszy niz MAX_DNI = Telegram Wazne. Brak pliku = tak samo (np. po reinstalu).
 * Pi trzyma backupy 14 dni — 7 dni zostawia tydzien zapasu na wlaczenie laptopa.
 * Harmonogram: akcja GUI „system_backup_pull_check”, cron 12:00 — alarm raz dziennie do skutku.
 */

require_once __DIR__ . '/lib/_log.inc.php';

// Marker file => [who pulls, max age in days]. Mac: laptop may stay closed for a week.
// cvm (admin VM, daily timer at 16:10) runs every day, so 3 days is plenty.
const ODBIORCY = [
    '/opt/tymos/backup/.last_pull'     => ['laptop', 7],
    '/opt/tymos/backup/.last_pull_cvm' => ['cvm', 3],
];

foreach (ODBIORCY as $plik => [$kto, $maxDni]) {
    $nazwa = is_file($plik) ? trim((string)file_get_contents($plik)) : '';
    $ts = preg_match('/tymos-(\d{4}-\d{2}-\d{2})\.tar\.gz/', $nazwa, $m) ? strtotime($m[1]) : false;

    if ($ts !== false && time() - $ts <= $maxDni * 86400) continue;

    $msg = $ts === false
        ? "⚠️ Backup TymOS: brak znacznika pobrania na {$kto} (" . basename($plik) . ")."
        : "⚠️ Backup TymOS: {$kto} nie pobral backupu od " . floor((time() - $ts) / 86400) . " dni (ostatni {$m[1]}).";
    tymos_log('WARN', $msg);

    $proc = popen('php /opt/tymos/actions/telegram_send.php > /dev/null 2>&1', 'w');
    if ($proc) { fwrite($proc, json_encode(['type' => 'text', 'msg' => $msg, 'chat' => 'alert'])); pclose($proc); }
}
