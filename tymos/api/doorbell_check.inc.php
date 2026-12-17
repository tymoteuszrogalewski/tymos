<?php // GET — czy KTOS WLASNIE DZWONI (pulsujaca sluchawka w card_camera_doorbell).
// Zrodlo: `settings.doorbell_last_ring` — stempel czasu stawiany przez actions/alarm_notify.php
// przy celach 'dzwonek_*'. Okno 180 s (= podgrzany stream rozmowy, alarm_notify.php) gasnie samo, wiec po rozmowie nie ma czego kasowac.
//
// Dwie odrzucone drogi, zeby nikt nie wracal:
//   - log z fraza 'doorbell=True' (pierwotna wersja tego API) — takich wpisow NIGDY nie bylo,
//     wiec zwracalo zawsze 0,
//   - tabela tymos_sounds — cele 'dzwonek_gong'/'dzwonek_osoba' celowo nie maja 'snd' (user ma
//     fizyczne dzwonki w gniazdkach), wiec dzwonek nie zostawia tam ani jednego wiersza.
// Samo devices.last_state dev623 tez nie wystarcza: pole `doorbell` wraca do 0 po chwili, a jego
// `__ts` rusza takze przy zbiorowym republishu stanu z kamery.
$r = $db->query("SELECT v FROM settings WHERE k='doorbell_last_ring' LIMIT 1");
$t = ($r && $row = $r->fetch_row()) ? (int)$row[0] : 0;
// Answered on any device (api doorbell_ack) -> this ring no longer pulses anywhere.
$r = $db->query("SELECT v FROM settings WHERE k='doorbell_ring_ack' LIMIT 1");
$ack = ($r && $row = $r->fetch_row()) ? (int)$row[0] : 0;
// Front door opened after the ring (dev 1182 "Przedsionek Drzwi", __val_ts.contact['0'] = last change
// to open) -> someone went to the door or the visitor came in: the ring is handled, stop pulsing.
$r = $db->query("SELECT last_state FROM devices WHERE id = 1182");
$st = ($r && $row = $r->fetch_row()) ? json_decode((string)$row[0], true) : [];
$opened = (float)($st['__val_ts']['contact']['0'] ?? 0);
// Ringing handset only on devices with the `alerts` flag (the iPad kiosk) — Admin -> Dostep.
if (!tymos_can('alerts')) $t = 0;
echo json_encode(['t' => ($t > $ack && $opened < $t && time() - $t <= 180) ? $t : 0]);
