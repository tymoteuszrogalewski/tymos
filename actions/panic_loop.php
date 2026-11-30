#!/usr/bin/env php
<?php
/**
 * panic_loop.php — ALARM PANIC (2026-11-29): miganie wszystkimi swiatlami domu.
 *
 * Tryb w helperze `panic_mode`: off / disco / alarm. Wlacza go przycisk na kamerze dzwonka
 * (api/panic_set.inc.php), ktory od razu odpala ten skrypt. Akcja cron system_panic_watchdog
 * (co minute) odpala go tez — po restarcie Pi petla wraca sama, a gdy nic nie trzeba, skrypt
 * konczy sie w milisekundach.
 *
 * Wzor (oba tryby, user 2026-11-29): po kolei kazdy kanal ON (komenda za komenda, ~50 ms),
 * 1 s przerwy, po kolei kazdy kanal OFF, 1 s przerwy, i w kolko. Bez grupy Zigbee — broadcast
 * co sekunde zapchalby tablice broadcastow koordynatora.
 *
 * Wymuszenie: petla co cykl wysyla stan sama, wiec wlacznik scienny czy inna akcja przegrywa
 * najpozniej w nastepnym cyklu. Dodatkowo plik flagi TYMOS_PANIC_FLAG mowi demonowi i skryptom
 * (multiclick, symulacja obecnosci, basen, device_cmd), zeby nie ruszaly swiatel z listy.
 *
 * Przed startem zapisuje stany swiatel (settings.panic_snapshot), po wylaczeniu je przywraca.
 * Snapshot w DB przezywa restart Pi w trakcie alarmu.
 *
 * Nigdy sie nie wylacza sam — tylko gdy user przestawi panic_mode na off.
 */

require_once __DIR__ . '/lib/_log.inc.php';

// Kolejnosc = kolejnosc zapalania: najpierw zewnatrz (widac od sasiadow), potem srodek.
// [dev_id, pole stanu]. Nowe swiatlo = nowa linia.
$CHANNELS = [
    [555,  'state'],     // Front Swiatlo Drzwi
    [877,  'state'],     // Parking Swiatlo
    [854,  'state'],     // Ogrod Swiatlo
    [853,  'state'],     // Garaz Swiatlo
    [13,   'state'],     // Logo
    [1035, 'state'],     // Basen Oswietlenie
    [870,  'state'],     // Przedsionek Swiatlo
    [526,  'state_l1'],  // Korytarz
    [526,  'state_l2'],  // Schody
    [847,  'state'],     // WC Swiatlo
    [848,  'state'],     // Techniczny Swiatlo
    [815,  'state'],     // Pierdolnik Swiatlo
    [1184, 'state'],     // Sypialnia Swiatlo
    [1183, 'state'],     // Sypialnia Swiatlo Tymek
    [1191, 'state'],     // Sypialnia Swiatlo Nika
];
$STEP_US  = 150000;  // odstep miedzy komendami w serii (50 ms = zewnetrzne S60 nie nadazaly, kolejka Z2M, 2026-11-29)
$PAUSE_US = 2000000; // przerwa po serii ON i po serii OFF
$AVAIL_EVERY = 20;   // co tyle serii odswiez liste dostepnych urzadzen

$LOCK = '/tmp/tymos/panic.lock';

$lf = @fopen($LOCK, 'c');
if (!$lf) { tymos_log('ERROR', "panic_loop: nie moge otworzyc {$LOCK}"); exit(1); }
@chmod($LOCK, 0666);   // petle odpala raz Apache (www-data), raz cron (root)
if (!flock($lf, LOCK_EX | LOCK_NB)) exit(0);   // petla juz chodzi

$db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_TYM, DB_PORT);
if ($db->connect_error) { tymos_log('ERROR', 'panic_loop: DB ' . $db->connect_error); exit(1); }

function val($q) { global $db; $r = $db->query($q); return ($r && $row = $r->fetch_row()) ? $row[0] : null; }

function panic_mode() {
    global $db;
    if (!@$db->ping()) {
        // DB chwilowo padla — nie przerywamy alarmu, trzymamy ostatni tryb
        return $GLOBALS['lastMode'] ?? 'off';
    }
    $m = val("SELECT value FROM helpers WHERE name='panic_mode' LIMIT 1");
    return in_array($m, ['disco', 'alarm'], true) ? $m : 'off';
}

function setting_get($k) { global $db; return val("SELECT v FROM settings WHERE k='" . $db->real_escape_string($k) . "' LIMIT 1"); }
function setting_set($k, $v) {
    global $db;
    $db->query("INSERT INTO settings (k, v) VALUES ('" . $db->real_escape_string($k) . "', '"
             . $db->real_escape_string((string)$v) . "') ON DUPLICATE KEY UPDATE v = VALUES(v)");
}

// ---- MQTT: jedno trwale polaczenie (QoS 0), ponowne laczenie przy bledzie ----
$mq = null;
function mq_connect() {
    global $mq;
    $mq = @fsockopen(MQTT_HOST, 1883, $errno, $errstr, 2);
    if (!$mq) { $mq = null; return false; }
    stream_set_timeout($mq, 2);
    $cid = 'tymos_panic_' . getmypid();
    $p = chr(0) . chr(4) . 'MQTT' . chr(4) . chr(0xC2) . chr(0) . chr(60)
       . chr(0) . chr(strlen($cid)) . $cid
       . chr(0) . chr(strlen(MQTT_USER)) . MQTT_USER
       . chr(0) . chr(strlen(MQTT_PASS)) . MQTT_PASS;
    fwrite($mq, chr(0x10) . chr(strlen($p)) . $p);
    $r = fread($mq, 4);
    if (strlen($r) < 4 || ord($r[3]) !== 0) { fclose($mq); $mq = null; return false; }
    return true;
}
function mq_pub($topic, $payload) {
    global $mq;
    if (!$mq && !mq_connect()) return false;
    $body = chr(strlen($topic) >> 8) . chr(strlen($topic) & 0xFF) . $topic . $payload;
    $n = strlen($body); $rl = '';
    do { $b = $n % 128; $n = intdiv($n, 128); if ($n > 0) $b |= 0x80; $rl .= chr($b); } while ($n > 0);
    if (@fwrite($mq, chr(0x30) . $rl . $body) === false) {
        @fclose($mq); $mq = null;
        if (!mq_connect()) return false;
        return @fwrite($mq, chr(0x30) . $rl . $body) !== false;
    }
    return true;
}

// ---- urzadzenia ----
$ids = array_values(array_unique(array_column($CHANNELS, 0)));
$names = []; $avail = [];
function load_devices() {
    global $db, $ids, $names, $avail;
    $r = $db->query("SELECT id, device, available FROM devices WHERE id IN (" . implode(',', $ids) . ")");
    while ($r && $row = $r->fetch_assoc()) {
        $names[(int)$row['id']] = $row['device'];
        $avail[(int)$row['id']] = ((int)$row['available'] === 1);
    }
}

function write_flag($mode) {
    global $ids;
    $tmp = TYMOS_PANIC_FLAG . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode(['mode' => $mode, 'devs' => $ids]));
    @chmod($tmp, 0666);
    rename($tmp, TYMOS_PANIC_FLAG);
}

function series($state) {
    global $CHANNELS, $names, $avail, $STEP_US;
    foreach ($CHANNELS as [$id, $field]) {
        if (empty($avail[$id]) || empty($names[$id])) continue;   // offline: nie spamujemy Z2M
        mq_pub("zigbee2mqtt/{$names[$id]}/set", json_encode([$field => $state]));
        usleep($STEP_US);
    }
}

function restore() {
    global $CHANNELS, $names, $avail, $STEP_US;
    // Snapshot = ciag 0/1 w kolejnosci $CHANNELS (kolumna settings.v jest krotka)
    $snap = (string)setting_get('panic_snapshot');
    $n = 0;
    if (strlen($snap) === count($CHANNELS)) {
        foreach ($CHANNELS as $i => [$id, $field]) {
            if (empty($avail[$id]) || empty($names[$id])) continue;
            mq_pub("zigbee2mqtt/{$names[$id]}/set", json_encode([$field => ($snap[$i] === '1') ? 'ON' : 'OFF']));
            $n++;
            usleep($STEP_US);
        }
    } elseif ($snap !== '') {
        tymos_log('WARN', 'panic_loop: snapshot nie pasuje do listy swiatel (zmieniona lista?) — nie przywracam');
    }
    setting_set('panic_snapshot', '');
    return $n;
}

function snapshot() {
    global $CHANNELS;
    $snap = '';
    foreach ($CHANNELS as [$id, $field]) {
        $ls = json_decode((string)val("SELECT last_state FROM devices WHERE id={$id}"), true) ?: [];
        $snap .= (strtoupper((string)($ls[$field] ?? 'OFF')) === 'ON') ? '1' : '0';
    }
    setting_set('panic_snapshot', $snap);
}

load_devices();
$lastMode = panic_mode();

// ---- tryb off: posprzataj, jesli zostala flaga albo snapshot (petla padla / restart Pi) ----
if ($lastMode === 'off') {
    if (tymos_panic_active() || (string)setting_get('panic_snapshot') !== '') {
        @unlink(TYMOS_PANIC_FLAG);
        $n = restore();
        tymos_log('INFO', "panic_loop: sprzatanie po alarmie, przywrocono {$n} kanalow");
    }
    exit(0);
}

// ---- start ----
if ((string)setting_get('panic_snapshot') === '') snapshot();   // po restarcie Pi snapshot juz jest
write_flag($lastMode);
tymos_log('INFO', "panic_loop: START tryb={$lastMode}");

$state = 'ON';
$serie = 0;
while (true) {
    series($state);
    usleep($PAUSE_US);
    $state = ($state === 'ON') ? 'OFF' : 'ON';

    $mode = panic_mode();
    if ($mode === 'off') break;
    if ($mode !== $lastMode) { write_flag($mode); tymos_log('INFO', "panic_loop: zmiana trybu {$lastMode} -> {$mode}"); $lastMode = $mode; }
    if (++$serie % $AVAIL_EVERY === 0) load_devices();
}

// ---- stop: najpierw flaga (akcje znow dzialaja), potem stany sprzed alarmu ----
@unlink(TYMOS_PANIC_FLAG);
$n = restore();
tymos_log('INFO', "panic_loop: STOP, przywrocono {$n} kanalow");
exit(0);
