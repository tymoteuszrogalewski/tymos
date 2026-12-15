#!/usr/bin/env php
<?php
/**
 * fw_check.php — is the TymOS firewall (nftables table inet tymos_fw, scripts/tymos-fw.sh) loaded?
 * Missing table (e.g. broken fw.conf at boot = Pi left open) or input policy different from IN_MODE
 * in fw.conf = Telegram alert. One message when it breaks, one when it works again.
 * Schedule: GUI action "system_fw_check", cron every 10 min.
 */

require_once __DIR__ . '/lib/_log.inc.php';

const FW_CONF = '/opt/tymos/etc/firewall/fw.conf';
const FLAG    = '/run/tymos-fw/alert_sent';   // tmpfs: after a reboot a still-broken firewall alerts again

function fw_send($msg) {
    $proc = popen('php /opt/tymos/actions/telegram_send.php > /dev/null 2>&1', 'w');
    if ($proc) {
        fwrite($proc, json_encode(['type' => 'text', 'msg' => $msg, 'chat' => 'alert', 'alarm' => true]));
        pclose($proc);
    }
}

// Expected input policy: IN_MODE="drop" -> drop, "log" -> accept (default in tymos-fw.sh: drop)
$inMode = 'drop';
$conf = is_file(FW_CONF) ? (string)file_get_contents(FW_CONF) : '';
if (preg_match('/^\s*IN_MODE="?(drop|log)"?/m', $conf, $m)) $inMode = $m[1];
$expected = $inMode === 'log' ? 'accept' : 'drop';

$out = [];
exec('/usr/sbin/nft list chain inet tymos_fw input 2>&1', $out, $rc);
$text = implode("\n", $out);

$problem = '';
if ($rc !== 0) {
    $problem = 'zapora NIE jest wlaczona (brak tabeli tymos_fw) - Pi przyjmuje wszystko';
} elseif (!preg_match('/hook input .* policy (\w+);/', $text, $p)) {
    $problem = 'nie da sie odczytac polityki lancucha input';
} elseif ($p[1] !== $expected) {
    $problem = "polityka input = {$p[1]}, a fw.conf (IN_MODE={$inMode}) oczekuje {$expected}";
}

if ($problem !== '') {
    if (!is_file(FLAG)) {
        $msg = "⚠️ Firewall TymOS: {$problem}. Sprawdz: systemctl status tymos-fw; /opt/tymos/scripts/tymos-fw.sh check";
        tymos_log('ERROR', $msg);
        fw_send($msg);
        @mkdir(dirname(FLAG), 0700, true);
        touch(FLAG);
    }
    exit(0);
}

if (is_file(FLAG)) {
    unlink(FLAG);
    $msg = "✅ Firewall TymOS znowu dziala (input policy {$expected}).";
    tymos_log('INFO', $msg);
    fw_send($msg);
}
