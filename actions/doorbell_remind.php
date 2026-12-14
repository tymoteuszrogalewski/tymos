#!/usr/bin/env php
<?php
/**
 * Doorbell reminder: nobody answered -> the kiosk plays the gong again after a while.
 * Started in the background by alarm_notify.php on every button press (target dzwonek_gong):
 *   doorbell_remind.php <ring_ts>
 * Before each reminder it checks that the ring is still unhandled:
 *   - it is still the LATEST press (settings.doorbell_last_press; a newer press rang the house chimes and has its own reminder),
 *   - nobody answered in TymOS (settings.doorbell_ring_ack, api/doorbell_ack),
 *   - the front door was not opened since the ring (dev 1182 "Przedsionek Drzwi": someone from
 *     the household went to the door, or the visitor let himself in with a key).
 * The house chimes are not touched — they ring from the doorbell itself on every press.
 */
require_once __DIR__ . '/lib/_log.inc.php';

const REMIND_AFTER = [30, 60];   // seconds after the press
const DOOR_DEV     = 1182;       // Przedsionek Drzwi (contact: true = closed)

$ring = (int)($argv[1] ?? 0);
if ($ring <= 0) exit(1);

$start = time();
foreach (REMIND_AFTER as $after) {
    $wait = $ring + $after - time();
    if ($wait > 0) sleep($wait);

    $db = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_TYM, DB_PORT);
    if ($db->connect_error) { tymos_log('ERROR', 'doorbell_remind: DB ' . $db->connect_error); exit(1); }
    $set = [];
    $r = $db->query("SELECT k, v FROM settings WHERE k IN ('doorbell_last_press', 'doorbell_ring_ack')");
    while ($r && $row = $r->fetch_row()) $set[$row[0]] = (int)$row[1];
    if (($set['doorbell_last_press'] ?? 0) !== $ring) exit(0);  // newer press took over
    if (($set['doorbell_ring_ack'] ?? 0) >= $ring) exit(0);     // answered in TymOS

    $r = $db->query("SELECT last_state FROM devices WHERE id = " . DOOR_DEV);
    $st = ($r && $row = $r->fetch_row()) ? json_decode((string)$row[0], true) : [];
    $openedAt = (float)($st['__val_ts']['contact']['0'] ?? 0);   // last change to contact=false (open)
    if ($openedAt >= $ring || ($st['contact'] ?? true) === false) exit(0);   // door opened -> handled

    $db->query("INSERT INTO tymos_sounds (sound) VALUES ('dzwonek_gong')");
    tymos_log('INFO', "doorbell_remind: nikt nie odebral dzwonka z " . date('H:i:s', $ring) . " — gong na kiosku (+{$after} s)");
    $db->close();
}
