<?php
/**
 * rec.php — historia nagran kamer: jeden obraz, pod nim os czasu sterowana palcem.
 *   - przeciagniecie osi jednym palcem = przewijanie (srodkowa kreska = ogladany moment),
 *   - jeden palec w gore/dol = zoom osi (od ~20 s do doby; os ruchu blokuje sie po pierwszych
 *     ~8 px: w bok tylko czas, pionowo tylko zoom), dwa palce tez, na Macu kolko myszy,
 *   - kropki = zdarzenia (dzwonek, osoba, drzwi); dotkniecie kropki = 5 s przed zdarzeniem,
 *   - przesuniecie palcem po obrazie w bok = inna kamera, ten sam moment,
 *   - Zaznacz = pauza + fragment wybierany dwoma uchwytami (obraz pokazuje klatke pod uchwytem),
 *     potem Pobierz -> MP4 bez przekodowania. Puszczenie osi NIE wlacza odtwarzania, jesli stalo.
 * Niebieski pasek = nagranie HD (odtwarzanie HLS, Safari natywnie), szary = tylko podglad
 * poklatkowy (klatka co 10 s) — wtedy zamiast filmu pokazuje sie najblizsza klatka.
 * Dane: api rec_index / rec_m3u8 / rec_file / rec_export (inc/rec.inc.php).
 */
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Content-Type: text/html; charset=UTF-8');
require_once __DIR__ . '/inc/rec.inc.php';
$cam0 = isset(REC_CAMS[$_GET['cam'] ?? '']) ? $_GET['cam'] : 'dzwonek';
// ?t=<epoch> (link from Telegram under an event photo): open at that moment, 5 s before it, like an event dot.
$t0 = (int)($_GET['t'] ?? 0);
if ($t0 > time() || $t0 < time() - 90 * 86400) $t0 = 0;
?><!DOCTYPE html>
<html lang="pl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no, viewport-fit=cover">
<meta name="apple-mobile-web-app-capable" content="yes">
<title>TymOS — nagrania</title>
<style>
:root { --bg:#1a1a1a; --card:#232323; --lane:#2c2c2c; --text:#e1e1e1; --dim:#9a9a9a; --accent:#03a9f4; --red:#e74c3c; --sel:#ffc107; --r:12px; }
* { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
html, body { margin: 0; height: 100%; background: var(--bg); color: var(--text); font: 15px -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
             overflow: hidden; user-select: none; -webkit-user-select: none; touch-action: none; }
#app { display: flex; flex-direction: column; height: 100%; gap: 8px;
       padding: calc(env(safe-area-inset-top) + 8px) calc(env(safe-area-inset-right) + 10px) calc(env(safe-area-inset-bottom) + 10px) calc(env(safe-area-inset-left) + 10px); }
button { font: inherit; color: inherit; border: 0; background: none; cursor: pointer; touch-action: manipulation; }
svg { display: block; }
/* top: segmented camera switch + close */
#top { display: flex; align-items: center; gap: 8px; }
#seg { display: flex; flex: 1; background: var(--card); border-radius: 22px; padding: 3px; gap: 2px; }
.chip { flex: 1; text-align: center; padding: 9px 6px; border-radius: 19px; color: var(--dim); font-weight: 600; font-size: 14px; transition: background .2s, color .2s; }
.chip.on { background: linear-gradient(#29b6f6, #0288d1); color: #fff; }   /* same blue as HD on the timeline */
.ib { width: 44px; height: 44px; border-radius: 50%; background: var(--card); color: var(--text); display: flex; align-items: center; justify-content: center; flex: none; }
.ib:active, .pill:active { filter: brightness(1.35); }
/* picture */
#view { position: relative; flex: 1; min-height: 0; background: #000; border-radius: var(--r); overflow: hidden; }
#zoom { position: absolute; inset: 0; transform-origin: 0 0; will-change: transform; }
#view video, #view img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: contain; }
#zoomOut { position: absolute; right: 10px; bottom: 10px; padding: 6px 11px; border-radius: 12px; color: #fff; font-size: 13px; font-weight: 600; display: none; }
#msg { position: absolute; left: 50%; top: 50%; transform: translate(-50%,-50%); color: var(--dim); font-size: 15px; text-align: center; pointer-events: none; }
#msg:not(:empty) { background: rgba(20,20,20,.7); color: #e1e1e1; padding: 8px 14px; border-radius: 12px; z-index: 3; }
.glass { background: rgba(20,20,20,.55); -webkit-backdrop-filter: blur(10px); backdrop-filter: blur(10px); border: 1px solid rgba(255,255,255,.08); }
#hud { position: absolute; left: 10px; top: 10px; display: flex; gap: 6px; pointer-events: none; }
#hud span { padding: 4px 9px; border-radius: 10px; font-size: 12px; font-weight: 600; letter-spacing: .3px; display: inline-flex; align-items: center; gap: 6px; }
#hud i { width: 7px; height: 7px; border-radius: 50%; display: inline-block; }
#liveTag { background: rgba(231,76,60,.9) !important; color: #fff; display: none !important; }
#liveTag.on { display: inline-flex !important; }
#time { position: absolute; left: 10px; bottom: 10px; padding: 6px 12px; border-radius: 12px; pointer-events: none;
        font-size: 20px; font-weight: 600; font-variant-numeric: tabular-nums; }
#time small { font-size: 12px; color: var(--dim); font-weight: 500; margin-left: 8px; }
#mute { position: absolute; right: 10px; top: 10px; padding: 7px 12px; border-radius: 12px; color: #fff; font-size: 13px; font-weight: 600; display: none; }
/* gap card: no recording here (hole) or the remote archive is unreachable */
#gap { position: absolute; inset: 0; display: none; align-items: center; justify-content: center; z-index: 2; pointer-events: none;
       background: repeating-linear-gradient(135deg, #151515 0 14px, #1b1b1b 14px 28px); }
#gap.on { display: flex; }
#gap .card { text-align: center; padding: 18px 24px 16px; border-radius: 18px; max-width: 86%; }
#gap .ico { width: 54px; height: 54px; margin: 0 auto 10px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
            background: rgba(255,255,255,.06); color: #8d8d8d; }
#gap.off .ico { background: rgba(149,117,205,.16); color: #b39ddb; }
#gap .t1 { font-size: 17px; font-weight: 700; color: #e9e9e9; }
#gap .t2 { margin-top: 5px; font-size: 14px; font-weight: 600; color: #bdbdbd; font-variant-numeric: tabular-nums; }
#gap .t3 { margin-top: 7px; font-size: 13px; color: var(--dim); line-height: 1.35; }
#gap .bar { height: 3px; margin: 12px auto 0; width: 120px; border-radius: 2px; background: rgba(255,255,255,.1); overflow: hidden; display: none; }
#gap .bar i { display: block; height: 100%; width: 100%; background: var(--accent); transform-origin: 0 50%; }
#gap.hop .bar { display: block; }
#gap.hop .bar i { animation: gapbar var(--hop, 3s) linear forwards; }
@keyframes gapbar { from { transform: scaleX(0); } to { transform: scaleX(1); } }
#archOff { display: none !important; color: #d1c4e9; }
#archOff.on { display: inline-flex !important; }
/* controls */
#ctl { display: flex; align-items: center; justify-content: space-between; gap: 4px; }
#sel { display: grid; grid-template-columns: 1fr auto 1fr; align-items: center; gap: 8px; }
@media (max-width: 420px) { #ctl .ib:not(#bPlay) { width: 42px; height: 42px; } .mid { gap: 8px !important; } }
.mid { display: flex; align-items: center; gap: 14px; }
.pill { height: 40px; padding: 0 14px; border-radius: 20px; background: var(--card); font-size: 14px; font-weight: 600; display: inline-flex; align-items: center; gap: 7px; white-space: nowrap; }
.l { justify-self: start; } .r { justify-self: end; }
#bPlay { width: 58px; height: 58px; background: var(--accent); color: #fff; box-shadow: 0 4px 16px rgba(3,169,244,.35); }
#bLive.on { background: rgba(231,76,60,.18); color: #ff6b5b; }
#bPrevEv:disabled, #bNextEv:disabled { opacity: .35; }
#sel { display: none; }
#selInfo { font-size: 15px; font-weight: 600; color: var(--sel); font-variant-numeric: tabular-nums; }
#bGo { background: var(--accent); color: #fff; }
#bAll.save, #bGo.save { background: #2ecc71; color: #fff; }
#bAll:disabled, #bGo:disabled { opacity: .6; }
@media (max-width: 420px) { #bAllT { display: none; } #bAll { padding: 0 11px; } #bGo { padding: 0 12px; } }
/* timeline */
#tl { position: relative; height: 104px; background: var(--card); border-radius: var(--r); flex: none; }
#tl canvas { width: 100%; height: 100%; display: block; border-radius: var(--r); }
#tip { position: absolute; bottom: calc(100% + 8px); transform: translateX(-50%); padding: 7px 12px; border-radius: 10px;
       font-size: 13px; font-weight: 600; white-space: nowrap; display: none; pointer-events: none; z-index: 5; }
</style>
</head>
<body>
<div id="app">
  <div id="top">
    <div id="seg"><?php foreach (REC_CAMS as $k => $l) echo '<button class="chip" data-cam="' . $k . '">' . $l . '</button>'; ?></div>
    <button class="ib" id="close" title="Zamknij"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
  </div>
  <div id="view">
    <div id="zoom">
      <video id="vidA" playsinline webkit-playsinline preload="auto"></video>
      <video id="vidB" playsinline webkit-playsinline preload="auto" style="visibility:hidden"></video>
      <img id="img" alt="" style="display:none">
    </div>
    <div id="gap"><div class="card glass">
      <div class="ico"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M15.5 10.2 21 7v10l-3.3-1.9M14 17H5a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h1M10 7h4a2 2 0 0 1 2 2v3"/><path d="M3 3l18 18"/></svg></div>
      <div class="t1"></div><div class="t2"></div><div class="t3"></div><div class="bar"><i></i></div>
    </div></div>
    <div id="msg"></div>
    <div id="hud"><span id="badge" class="glass"></span><span id="liveTag" class="glass">NA ŻYWO</span><span id="archOff" class="glass"><i style="background:#9575cd"></i>Archiwum offline</span></div>
    <div id="time" class="glass"></div>
    <button id="mute" class="glass">Włącz dźwięk</button>
    <button id="zoomOut" class="glass"></button>
  </div>
  <div id="ctl">
    <button class="ib" id="bLive" title="Teraz (na żywo)"><svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="2.6" fill="currentColor" stroke="none"/><path d="M7.8 7.8a6 6 0 0 0 0 8.4M16.2 7.8a6 6 0 0 1 0 8.4M5 5a10 10 0 0 0 0 14M19 5a10 10 0 0 1 0 14"/></svg></button>
    <button class="ib" id="bPrevEv" title="Poprzednie zdarzenie"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><rect x="5" y="5" width="2.4" height="14" rx="1"/><path d="M19 5.6v12.8a.8.8 0 0 1-1.2.7L8.6 12.7a.8.8 0 0 1 0-1.4l9.2-6.4a.8.8 0 0 1 1.2.7z"/></svg></button>
    <div class="mid">
      <button class="ib" id="bBack" title="−10 s"><svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M2.6 12a9.4 9.4 0 1 0 2.75-6.65"/><polyline points="2.4 2.2 2.4 6.9 7.1 6.9"/><text x="12" y="14.4" font-size="6.4" font-weight="700" text-anchor="middle" fill="currentColor" stroke="none">10</text></svg></button>
      <button class="ib" id="bPlay" title="Odtwórz / pauza"></button>
      <button class="ib" id="bFwd" title="+10 s"><svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21.4 12a9.4 9.4 0 1 1-2.75-6.65"/><polyline points="21.6 2.2 21.6 6.9 16.9 6.9"/><text x="12" y="14.4" font-size="6.4" font-weight="700" text-anchor="middle" fill="currentColor" stroke="none">10</text></svg></button>
    </div>
    <button class="ib" id="bNextEv" title="Następne zdarzenie"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><rect x="16.6" y="5" width="2.4" height="14" rx="1"/><path d="M5 5.6v12.8a.8.8 0 0 0 1.2.7l9.2-6.4a.8.8 0 0 0 0-1.4L6.2 4.9A.8.8 0 0 0 5 5.6z"/></svg></button>
    <button class="ib" id="bExp" title="Zaznacz fragment do pobrania"><svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 4H5v16h3M16 4h3v16h-3"/></svg></button>
  </div>
  <div id="sel">
    <button class="pill l" id="bCancel">Anuluj</button>
    <span id="selInfo"></span>
    <div class="r" style="display:flex; gap:8px; align-items:center">
      <button class="pill" id="bGo"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg><span id="bGoT">Pobierz</span></button>
      <button class="pill" id="bAll" title="Pobierz ten sam zakres ze wszystkich kamer"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><rect x="2.5" y="8" width="13" height="10" rx="2"/><path d="M6 5h11a2 2 0 0 1 2 2v8M9.5 2h11a2 2 0 0 1 2 2v8"/></svg><span id="bAllT">Wszystkie</span></button>
    </div>
  </div>
  <div id="tl"><canvas id="cv"></canvas><div id="tip" class="glass"></div></div>
</div>
<?php /* hls.js 1.7.5 (light build, Apache-2.0, npm hls.js, sha512 sprawdzony 2026-12-14) — tylko dla
          przegladarek bez natywnego HLS (Firefox/Zen, Chrome). Safari/iOS gra natywnie. */
      $hlsjs = __DIR__ . '/js/hls.light.min.js';
      if (is_file($hlsjs)) echo '<script src="js/hls.light.min.js?v=' . filemtime($hlsjs) . '"></script>' . "\n"; ?>
<script>
// Live-UI marker for the shell's frame watchdog (index/doorbell.inc.js): without it the shell treats
// this page as a failed load of ui.php and reloads the frame every ~10 s.
window._tymosUiOk = true;
// Errors to the TymOS log (source='js') — no console on the phone/iPad.
window.onerror = function(m, f, l, c) { try { new Image().src = 'api.php?action=js_log&level=ERROR&msg=' + encodeURIComponent('rec.php: ' + m + ' @' + l + ':' + c); } catch (e) {} };
(function(){
var CAM = <?= json_encode($cam0) ?>;
var T0 = <?= $t0 ?>;
var CAMS = <?= json_encode(array_keys(REC_CAMS)) ?>;
var EV = { dzwonek: ['#ff9800', 'Dzwonek'], parking: ['#4caf50', 'Parking'], basen: ['#26a69a', 'Basen'],
           ogrod: ['#26a69a', 'Ogród'], przedsionek: ['#e74c3c', 'Drzwi'], garaz: ['#e74c3c', 'Garaż'],
           zalanie: ['#ab47bc', 'Zalanie'], test: ['#757575', 'Test'] };
var EVT = { dzwonek_gong: 'Dzwonek — ktoś zadzwonił', dzwonek_osoba: 'Osoba przy drzwiach', parking: 'Osoba na parkingu',
            basen: 'Osoba przy basenie', ogrod: 'Osoba w ogrodzie', przedsionek_otwarte: 'Drzwi przedsionka otwarte',
            garaz_otwarte: 'Garaż otwarty', test_nagrywania: 'Test nagrywania' };
var vids = [document.getElementById('vidA'), document.getElementById('vidB')], vid = vids[0], img = document.getElementById('img'), msg = document.getElementById('msg');
var liveTag = document.getElementById('liveTag'), badge = document.getElementById('badge'), timeEl = document.getElementById('time'), cv = document.getElementById('cv');
var ctx = cv.getContext('2d'), tl = document.getElementById('tl');
document.getElementById('close').onclick = function(){ location.href = 'ui.php'; };
// Mac keyboard: Escape leaves the selection first, then the whole history (back to the TymOS kiosk).
document.addEventListener('keydown', function(e){
    if (e.key !== 'Escape') return;
    e.preventDefault();
    if (sel) closeSel(); else location.href = 'ui.php';
});
var ICON = { play: '<svg width="26" height="26" viewBox="0 0 24 24"><path d="M8 5.5v13a1 1 0 0 0 1.5.86l10.5-6.5a1 1 0 0 0 0-1.72L9.5 4.64A1 1 0 0 0 8 5.5z" fill="currentColor"/></svg>',
             pause: '<svg width="26" height="26" viewBox="0 0 24 24" fill="currentColor"><rect x="6" y="5" width="4.2" height="14" rx="1.3"/><rect x="13.8" y="5" width="4.2" height="14" rx="1.3"/></svg>' };
// Event glyphs drawn on the timeline (24x24 paths, stroked white inside a coloured dot).
var GLYPH = { dzwonek: 'M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9M10.3 21a1.94 1.94 0 0 0 3.4 0',
              osoba: 'M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1',
              drzwi: 'M6 21V4a1 1 0 0 1 1-1h10a1 1 0 0 1 1 1v17M3 21h18M14 12h.01',
              woda: 'M12 2.7l5.7 5.6a8 8 0 1 1-11.3 0z', inne: 'M12 8v5M12 16h.01' };
var P2 = {}; try { for (var k in GLYPH) P2[k] = new Path2D(GLYPH[k]); } catch (e) {}
function glyphOf(ev) {
    if (ev.type === 'dzwonek_gong') return 'dzwonek';
    if (/^(przedsionek|garaz)/.test(ev.type)) return 'drzwi';
    if (/^zalanie/.test(ev.type)) return 'woda';
    if (/^(parking|basen|ogrod|dzwonek_osoba)/.test(ev.type)) return 'osoba';
    return 'inne';
}
// HD from the remote archive (already gone from the Pi's RAM) is violet: on the timeline and in the badge,
// so a slower start is explained.
function isRemote(t) { var r = idx && idx.cams[CAM] && idx.cams[CAM].remote || []; for (var i = 0; i < r.length; i++) if (t >= r[i][0] && t < r[i][1]) return true; return false; }
var badgeK = null;
function setBadge(k) {
    if (k) hideGap();
    if (k === 'hd' && isRemote(pos)) k = 'arch';
    if (k === badgeK) return; badgeK = k;
    badge.style.display = k ? '' : 'none';
    badge.innerHTML = k === 'hd' ? '<i style="background:var(--accent)"></i>HD' : k === 'arch' ? '<i style="background:#9575cd"></i>HD · archiwum'
                    : k === 'prev' ? '<i style="background:#8a8a8a"></i>Podgląd · co 10 s' : '';
}

var idx = null;               // api rec_index
var pos = Date.now() / 1000 - 15;   // watched moment (epoch s) = centre line of the timeline
var span = 600;               // seconds visible on the timeline
var playing = false, live = true, dragging = false;
var loaded = null;            // {cam, b, e} block loaded into <video>
var sel = null;               // export selection {a, b} or null

// ---- time in Europe/Warsaw (file names and labels), whatever the device time zone is ----
var fmt = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit',
                                             hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
function parts(t) { var s = fmt.format(new Date(t * 1000)); return { d: s.slice(0, 10), h: s.slice(11, 19) }; }
function now() { return Date.now() / 1000; }

// ---- data ----
function loadIndex(cb) {
    fetch('api.php?action=rec_index&_=' + Date.now()).then(function(r){ return r.json(); }).then(function(d){
        idx = d; draw(); document.getElementById('archOff').classList.toggle('on', d.archive === false); if (cb) cb();
    }).catch(function(){});
}
function blockAt(cam, t) {
    var bl = idx && idx.cams[cam] ? idx.cams[cam].blocks : [];
    for (var i = 0; i < bl.length; i++) if (t >= bl[i][0] && t < bl[i][1]) return { cam: cam, b: bl[i][0], e: bl[i][1] };
    return null;
}

// ---- gap card ----
function hm(t) { return parts(t).h; }
function dur(s) { s = Math.round(s); return s < 60 ? s + ' s' : s < 3600 ? Math.floor(s / 60) + ' min' + (s % 60 ? ' ' + s % 60 + ' s' : '')
                                         : Math.floor(s / 3600) + ' h' + (Math.floor(s % 3600 / 60) ? ' ' + Math.floor(s % 3600 / 60) + ' min' : ''); }
function inR(list, t) { for (var i = 0; i < (list || []).length; i++) if (t >= list[i][0] && t < list[i][1]) return list[i]; return null; }
function holeAt(t) {   // [from, to|null]: nothing of this camera (HD, preview, archive) around t
    var c = idx.cams[CAM], a = 0, b = null;
    [c.blocks, c.prev, c.off || []].forEach(function(l){ l.forEach(function(r){ if (r[1] <= t && r[1] > a) a = r[1]; if (r[0] > t && (b === null || r[0] < b)) b = r[0]; }); });
    return [a, b];
}
function showGap(kind, a, b, t3, hopSec) {
    var gapEl = document.getElementById('gap');
    vid.style.visibility = 'hidden'; img.style.display = 'none'; msg.textContent = ''; setBadge('');
    gapEl.className = 'on' + (kind === 'off' ? ' off' : '') + (hopSec ? ' hop' : '');
    gapEl.querySelector('.t1').textContent = kind === 'off' ? 'Archiwum chwilowo niedostępne' : kind === 'err' ? 'Nie udało się wczytać nagrania' : kind === 'hd' ? 'Brak nagrania HD' : 'Brak nagrania';
    var end = b === null || b > now() ? null : b;
    gapEl.querySelector('.t2').textContent = !a ? (end ? 'do ' + hm(end) : '') : hm(a) + ' – ' + (end ? hm(end) + '  ·  ' + dur(end - a) : 'teraz');
    gapEl.querySelector('.t3').textContent = t3 || '';
    if (hopSec) { var i = gapEl.querySelector('.bar i'), n = i.cloneNode(); gapEl.style.setProperty('--hop', hopSec + 's'); i.parentNode.replaceChild(n, i); }
}
function hideGap() { var g = document.getElementById('gap'); if (g && g.className) g.className = ''; }

// Playback reached the end of an HD block and more HD follows soon after (a hole in an event window,
// e.g. segments the archive could not fetch while the internet was down): card for a moment, then on.
var HOP_MAX = 900, HOP_SEC = 3, hopT = null;
function hop(end) {
    if (live || sel || !idx) return;
    var nx = null; idx.cams[CAM].blocks.forEach(function(b){ if (b[0] >= end - 1 && b[0] - end <= HOP_MAX && (!nx || b[0] < nx[0])) nx = b; });
    if (!nx) return;
    // Only a real hole: HD missing inside an event window (+-120 s), or nothing at all (no preview
    // either). The normal end of an event window followed by preview-only time just stops, as before.
    var c = idx.cams[CAM], inWin = idx.events.some(function(ev){ return end > ev.ts - 120 && end < ev.ts + 110; });
    var prevThere = c.prev.some(function(r){ return end + 5 >= r[0] && end + 5 < r[1]; });
    if (!inWin && prevThere) return;
    var off = inR(c.off, end + 1);
    showGap(off ? 'off' : prevThere ? 'hd' : 'hole', end, nx[0], 'Dalej od ' + hm(nx[0]), HOP_SEC);
    clearTimeout(hopT);
    hopT = setTimeout(function(){ hopT = null; if (!dragging && !sel && playing) { pos = nx[0]; commit(true); } }, HOP_SEC * 1000);
}

// ---- what is on screen for `pos` ----
function showPreview() {
    var c = idx && idx.cams[CAM]; if (!c) return;
    // prev = ranges of preview frames (RAM + remote archive); the server picks the nearest frame.
    var has = c.prev.some(function(r){ return pos >= r[0] - 12 && pos < r[1] + 2; });
    vid.style.visibility = 'hidden';
    if (!has) {
        var off = inR(c.off, pos), h = holeAt(pos);
        if (off) showGap('off', off[0], off[1], 'Nagranie jest na serwerze archiwum — wróci, gdy będzie połączenie.');
        else if (pos > now() - 20 && !h[1]) showGap('hole', h[0], null, 'Kamera nie nagrywa');
        else showGap('hole', h[0], h[1], idx.archive === false ? 'Brak połączenia z archiwum' : '');
        return;
    }
    var src = 'api.php?action=rec_frame&cam=' + CAM + '&t=' + Math.round(pos / 5) * 5;
    if (img.getAttribute('src') !== src) img.src = src;
    img.style.display = ''; msg.textContent = ''; setBadge('prev');
}
function commit(autoplay, seamless) {   // finger released / button: make the video show `pos`
    if (hopT) { clearTimeout(hopT); hopT = null; }
    var bk = idx && blockAt(CAM, pos);
    if (!bk) { vid.pause(); playing = false; showPreview(); updBtns(); return; }
    setBadge('hd'); msg.textContent = '';
    if (!seamless && loaded && loaded.cam === CAM && loaded.b === bk.b && pos < loaded.e) {
        seekVideo(pos - bk.b); show(); if (autoplay) play(); return;
    }
    var back = vids[0] === vid ? vids[1] : vids[0], want = bk, target = Math.max(0, pos - bk.b);
    pendingBlock = want;
    back.muted = vid.muted;
    if (!seamless) {
        // User action (open, scrub, camera switch): straight into the other <video>, seek, play.
        // (iOS buffers a video only after play(), so waiting for 'seeked' on a hidden one never ends.)
        var old = vid; vid = back; loaded = want;
        back.addEventListener('loadedmetadata', function once() {
            back.removeEventListener('loadedmetadata', once);
            if (want !== pendingBlock) return;
            try { back.currentTime = target; } catch (e) {}
            back.style.visibility = 'visible'; img.style.display = 'none';
            old.style.visibility = 'hidden'; old.pause();
            if (autoplay) play(); else { back.pause(); pendingBlock = null; }
        });
        setSrc(back, 'api.php?action=rec_m3u8&cam=' + CAM + '&b=' + bk.b + '&_=' + Date.now());
        // iOS does not even fetch the playlist (no 'loadedmetadata') until play() is called.
        back.style.visibility = 'visible'; img.style.display = 'none'; old.style.visibility = 'hidden'; old.pause();
        var p0 = back.play();
        if (p0 && p0.catch) p0.catch(function(){ vids.forEach(function(v){ v.muted = true; }); document.getElementById('mute').style.display = 'block'; back.play().catch(function(){}); });
        return;
    }
    // Live view extending the block: the newer playlist plays HIDDEN (that is what makes iOS buffer it)
    // from where the old video ends; when the old one ends we re-seek it to that point (already
    // buffered, instant) and swap — no black frame, no jump.
    function swap() {
        if (want !== pendingBlock) return;
        var old = vid; vid = back; loaded = want; pendingBlock = null;
        try { back.currentTime = target; } catch (e) {}
        back.style.visibility = 'visible'; img.style.display = 'none';
        old.style.visibility = 'hidden'; old.pause();
        play();
    }
    var started = false;
    back.addEventListener('playing', function pl() {
        back.removeEventListener('playing', pl);
        if (started) return; started = true;
        var old = vid, left = old.duration - old.currentTime;
        if (!old.paused && !old.ended && left > 0.15) {
            var t = setTimeout(swap, left * 1000 + 400);
            old.addEventListener('ended', function e1(){ old.removeEventListener('ended', e1); clearTimeout(t); swap(); });
        } else swap();
    });
    back.addEventListener('loadedmetadata', function once() {
        back.removeEventListener('loadedmetadata', once);
        try { back.currentTime = target; } catch (e) {}
        var p = back.play();
        if (p && p.catch) p.catch(function(){ back.muted = true; back.play().catch(function(){}); });
    });
    setSrc(back, 'api.php?action=rec_m3u8&cam=' + CAM + '&b=' + bk.b + '&_=' + Date.now());
}
var pendingBlock = null, lastErr = 0;
function vidErr(v) {
    if (v !== vid || !v.getAttribute('src') && !hlsOf[vids.indexOf(v)]) return;
    v.pause(); playing = false; loaded = null; updBtns();
    var again = Date.now() - lastErr < 30000; lastErr = Date.now();
    loadIndex(function(){
        if (again || blockAt(CAM, pos)) { showGap('err', 0, null, idx.archive === false ? 'Archiwum jest teraz nieosiągalne.' : 'Spróbuj ponownie za chwilę.'); }
        else commit(false);
    });
}
var NATIVE = !!vids[0].canPlayType('application/vnd.apple.mpegurl'), hlsOf = [null, null];
function setSrc(v, url) {
    if (NATIVE || !window.Hls || !Hls.isSupported()) { v.src = url; v.load(); return; }
    var i = vids.indexOf(v);
    if (hlsOf[i]) hlsOf[i].destroy();
    hlsOf[i] = new Hls({ enableWorker: true, maxBufferLength: 20 });
    hlsOf[i].loadSource(url); hlsOf[i].attachMedia(v);
    hlsOf[i].on(Hls.Events.ERROR, function(ev, d){ if (d && d.fatal) vidErr(v); });
}
function show() { vid.style.visibility = 'visible'; img.style.display = 'none'; hideGap(); }
function seekVideo(t) { try { if (vid.fastSeek && dragging) vid.fastSeek(t); else vid.currentTime = t; } catch (e) {} }
function play() {
    var p = vid.play(); playing = true; updBtns();
    if (p && p.catch) p.catch(function(){ vids.forEach(function(v){ v.muted = true; }); document.getElementById('mute').style.display = 'block'; vid.play().catch(function(){}); });
}
function pause() { vid.pause(); playing = false; updBtns(); }
document.getElementById('mute').onclick = function() { vids.forEach(function(v){ v.muted = false; }); this.style.display = 'none'; };
// Near the end of the block (live view): fetch the newer fragments ~1.5 s BEFORE the end and hand
// over to the hidden <video> seamlessly; 'ended' is the fallback (paused tab, slow network).
var extending = false;
function extend(v, ended) {
    if (v !== vid || extending || !loaded || dragging) return;
    extending = true;
    var end = loaded.b + (vid.duration || (loaded.e - loaded.b));   // where the old video stops
    loadIndex(function(){
        extending = false;
        var bk = blockAt(CAM, end - 0.5);
        if (!bk || (loaded && bk.b === loaded.b && bk.e <= loaded.e)) { if (ended && v === vid) hop(end); return; }   // nothing newer yet
        pos = end; commit(true, true);   // new video starts exactly where the old one ends
    });
}
// The play/pause button follows what the front video really does (the iOS start-up play() above
// can outlive a 'no autoplay' commit). A pause made by scrubbing (dragging) is not a user pause.
vids.forEach(function(v){
    v.addEventListener('playing', function(){ if (v === vid && !playing && !dragging) { playing = true; updBtns(); } });
    v.addEventListener('pause', function(){ if (v === vid && playing && !dragging && !pendingBlock && !v.ended) { playing = false; updBtns(); } });
});
vids.forEach(function(v){
    v.addEventListener('timeupdate', function(){ if (v === vid && playing && v.duration && v.duration - v.currentTime < 1.5) extend(v); });
    v.addEventListener('ended', function(){ if (v === vid) { extending = false; extend(v, true); } });
    // A segment that cannot be loaded (archive gone mid-play): re-read the index once — it then
    // leaves the unreachable part out and the gap card explains it; a second error = card at once.
    v.addEventListener('error', function(){ vidErr(v); });
});

// ---- timeline drawing ----
function resize() { var r = window.devicePixelRatio || 1; cv.width = tl.clientWidth * r; cv.height = tl.clientHeight * r; ctx.setTransform(r, 0, 0, r, 0, 0); draw(); }
function x2t(x) { return pos + (x - tl.clientWidth / 2) * span / tl.clientWidth; }
function t2x(t) { return tl.clientWidth / 2 + (t - pos) * tl.clientWidth / span; }
var STEPS = [5, 10, 30, 60, 120, 300, 600, 900, 1800, 3600, 7200, 10800, 21600];
function rr(x, y, w, h, r) { r = Math.min(r, w / 2, h / 2); ctx.beginPath(); ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r); ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath(); }
var LANE_Y = 36, LANE_H = 18;
function draw() {
    var W = tl.clientWidth, H = tl.clientHeight; if (!W) return;
    ctx.clearRect(0, 0, W, H);
    var t0 = x2t(0), t1 = x2t(W), tn = now(), xn = t2x(tn);
    // lane
    ctx.fillStyle = '#2c2c2c'; rr(8, LANE_Y, W - 16, LANE_H, LANE_H / 2); ctx.fill();
    ctx.save(); rr(8, LANE_Y, W - 16, LANE_H, LANE_H / 2); ctx.clip();
    if (idx) {
        var c = idx.cams[CAM];
        ctx.fillStyle = '#454545';   // preview only
        c.prev.forEach(function(r){ if (r[1] > t0 && r[0] < t1) { rr(t2x(r[0]), LANE_Y + 5, Math.max(3, t2x(r[1]) - t2x(r[0])), LANE_H - 10, 4); ctx.fill(); } });
        (c.off || []).forEach(function(r){   // in the archive, unreachable now: violet hatching
            if (r[1] <= t0 || r[0] >= t1) return;
            var x0 = t2x(r[0]), w = Math.max(3, t2x(r[1]) - x0);
            ctx.save(); rr(x0, LANE_Y + 3, w, LANE_H - 6, 6); ctx.clip();
            ctx.fillStyle = 'rgba(149,117,205,.18)'; ctx.fillRect(x0, LANE_Y, w, LANE_H);
            ctx.strokeStyle = 'rgba(149,117,205,.55)'; ctx.lineWidth = 2;
            for (var hx = x0 - LANE_H; hx < x0 + w; hx += 7) { ctx.beginPath(); ctx.moveTo(hx, LANE_Y + LANE_H); ctx.lineTo(hx + LANE_H, LANE_Y); ctx.stroke(); }
            ctx.restore();
        });
        var gr = ctx.createLinearGradient(0, LANE_Y, 0, LANE_Y + LANE_H); gr.addColorStop(0, '#29b6f6'); gr.addColorStop(1, '#0288d1');
        ctx.fillStyle = gr;          // HD of this camera
        c.blocks.forEach(function(b){ if (b[1] > t0 && b[0] < t1) { rr(t2x(b[0]), LANE_Y, Math.max(4, t2x(b[1]) - t2x(b[0])), LANE_H, LANE_H / 2); ctx.fill(); } });
        var gv = ctx.createLinearGradient(0, LANE_Y, 0, LANE_Y + LANE_H); gv.addColorStop(0, '#9575cd'); gv.addColorStop(1, '#673ab7');
        (c.remote || []).forEach(function(r){   // remote archive: violet, inside the rounded HD shape
            if (r[1] <= t0 || r[0] >= t1) return;
            c.blocks.forEach(function(b){ if (b[1] <= r[0] || b[0] >= r[1]) return;
                ctx.save(); rr(t2x(b[0]), LANE_Y, Math.max(4, t2x(b[1]) - t2x(b[0])), LANE_H, LANE_H / 2); ctx.clip();
                ctx.fillStyle = gv; ctx.fillRect(t2x(r[0]), LANE_Y, t2x(r[1]) - t2x(r[0]), LANE_H); ctx.restore(); });
        });
    }
    // future: soft stripes
    if (xn < W) {
        ctx.fillStyle = 'rgba(35,35,35,.85)'; ctx.fillRect(xn, LANE_Y, W - xn, LANE_H);
        ctx.strokeStyle = 'rgba(255,255,255,.05)'; ctx.lineWidth = 2;
        for (var sx = xn - LANE_H; sx < W; sx += 8) { ctx.beginPath(); ctx.moveTo(sx, LANE_Y + LANE_H); ctx.lineTo(sx + LANE_H, LANE_Y); ctx.stroke(); }
    }
    ctx.restore();
    if (idx) {   // other cameras' HD: thin line under the lane
        ctx.fillStyle = 'rgba(3,169,244,.35)';
        CAMS.forEach(function(k){ if (k !== CAM) idx.cams[k].blocks.forEach(function(b){ if (b[1] > t0 && b[0] < t1) { rr(t2x(b[0]), LANE_Y + LANE_H + 5, Math.max(2, t2x(b[1]) - t2x(b[0])), 3, 1.5); ctx.fill(); } }); });
    }
    // ticks + labels
    var step = STEPS[STEPS.length - 1]; for (var i = 0; i < STEPS.length; i++) if (STEPS[i] * W / span >= 76) { step = STEPS[i]; break; }
    var minor = step / (step >= 3600 ? 4 : step >= 60 ? 5 : 5);
    // Ticks and labels at their EXACT (sub-pixel) position, no rounding: canvas anti-aliases them,
    // so the whole scale glides smoothly. Any per-tick rounding made labels hop one by one while
    // scrolling or zooming (the "earthworm" effect).
    ctx.fillStyle = 'rgba(255,255,255,.12)';
    for (var t = Math.ceil(t0 / minor) * minor; t < t1; t += minor) ctx.fillRect(t2x(t) - .5, H - 30, 1, 4);
    ctx.font = '500 11px -apple-system, BlinkMacSystemFont, system-ui'; ctx.textAlign = 'center';
    for (t = Math.ceil(t0 / step) * step; t < t1; t += step) {
        var x = t2x(t), h = parts(t).h;
        ctx.fillStyle = 'rgba(255,255,255,.28)'; ctx.fillRect(x - .5, H - 31, 1, 7);
        ctx.fillStyle = '#8a8a8a'; ctx.fillText(step < 60 ? h : h.slice(0, 5), x, H - 11);
    }
    // events: coloured dot with a glyph, thin stem down to the lane
    if (idx) idx.events.forEach(function(e){
        if (e.ts < t0 - 20 || e.ts > t1 + 20) return;
        var col = (EV[e.src] || ['#9e9e9e'])[0], x = t2x(e.ts);
        ctx.fillStyle = col; ctx.globalAlpha = .55; ctx.fillRect(x - .75, 26, 1.5, LANE_Y - 26); ctx.globalAlpha = 1;
        ctx.beginPath(); ctx.arc(x, 15, 10, 0, 7); ctx.fill();
        ctx.lineWidth = 1.5; ctx.strokeStyle = '#232323'; ctx.stroke();
        var gp = P2[glyphOf(e)];
        if (gp) { ctx.save(); ctx.translate(x - 6, 9); ctx.scale(.5, .5); ctx.strokeStyle = '#fff'; ctx.lineWidth = 2.6; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.stroke(gp); ctx.restore(); }
    });
    // export selection
    if (sel) {
        var a = t2x(sel.a), b = t2x(sel.b);
        ctx.fillStyle = 'rgba(255,193,7,.14)'; ctx.fillRect(a, 4, b - a, H - 8);
        ctx.fillStyle = '#ffc107'; ctx.fillRect(a, 4, b - a, 2); ctx.fillRect(a, H - 6, b - a, 2);
        [a, b].forEach(function(hx){
            ctx.shadowColor = 'rgba(0,0,0,.5)'; ctx.shadowBlur = 6;
            ctx.fillStyle = '#ffc107'; rr(hx - 7, LANE_Y - 10, 14, LANE_H + 20, 5); ctx.fill(); ctx.shadowBlur = 0;
            ctx.fillStyle = 'rgba(0,0,0,.45)'; ctx.fillRect(hx - 2.5, LANE_Y - 1, 1.5, LANE_H + 2); ctx.fillRect(hx + 1, LANE_Y - 1, 1.5, LANE_H + 2);
        });
        var d = Math.round(sel.b - sel.a);
        document.getElementById('selInfo').textContent = Math.floor(d / 60) + ':' + ('0' + d % 60).slice(-2);
    }
    // playhead
    var cx = Math.round(W / 2);
    ctx.shadowColor = 'rgba(0,0,0,.6)'; ctx.shadowBlur = 4;
    ctx.fillStyle = '#fff'; ctx.fillRect(cx - 1, 4, 2, H - 36);
    ctx.beginPath(); ctx.moveTo(cx - 6, 2); ctx.lineTo(cx + 6, 2); ctx.lineTo(cx, 9); ctx.closePath(); ctx.fill();
    ctx.shadowBlur = 0;
    // edge fades
    var fl = ctx.createLinearGradient(0, 0, 26, 0); fl.addColorStop(0, '#232323'); fl.addColorStop(1, 'rgba(35,35,35,0)');
    ctx.fillStyle = fl; ctx.fillRect(0, 0, 26, H);
    var fr = ctx.createLinearGradient(W - 26, 0, W, 0); fr.addColorStop(0, 'rgba(35,35,35,0)'); fr.addColorStop(1, '#232323');
    ctx.fillStyle = fr; ctx.fillRect(W - 26, 0, 26, H);
    // time on the picture
    var p = parts(pos), today = parts(tn).d === p.d;
    var sub = !today ? p.d.slice(8, 10) + '.' + p.d.slice(5, 7) : (live ? '−' + Math.max(0, Math.round(tn - pos)) + ' s' : '');
    timeEl.innerHTML = p.h + (sub ? '<small>' + sub + '</small>' : '');
    if (badgeK === 'hd' || badgeK === 'arch') setBadge('hd');   // crossing between RAM and archive while playing
    liveTag.classList.toggle('on', live && playing);
}
function updBtns() {
    document.getElementById('bPlay').innerHTML = playing ? ICON.pause : ICON.play;
    document.getElementById('bLive').classList.toggle('on', live);
    document.querySelectorAll('.chip').forEach(function(c){ c.classList.toggle('on', c.dataset.cam === CAM); });
}

// ---- follow the video while playing ----
(function tick() {
    if (playing && !dragging && loaded && !vid.paused && !vid.seeking) pos = loaded.b + vid.currentTime;
    draw(); requestAnimationFrame(tick);
})();

// ---- timeline gestures: 1 finger = scrub, 2 = zoom, tap on dot = jump, handles in export mode ----
var g = null;
function tp(e) { var r = tl.getBoundingClientRect(); return Array.prototype.map.call(e.touches || [e], function(t){ return t.clientX - r.left; }); }
function ty(e) { var t = e.touches ? e.touches[0] : e; return t ? t.clientY : 0; }
function onDown(e) {
    var xs = tp(e); e.preventDefault();
    if (xs.length >= 2) { g = { zoom: true, d0: Math.abs(xs[0] - xs[1]) || 1, s0: span }; return; }
    var x = xs[0];
    if (sel) {
        if (Math.abs(x - t2x(sel.a)) < 26) { g = { handle: 'a' }; return; }
        if (Math.abs(x - t2x(sel.b)) < 28) { g = { handle: 'b' }; return; }
    }
    // One finger: the first ~8 px decide the axis and lock it — sideways = time only, up/down = zoom only.
    g = { x0: x, y0: ty(e), p0: pos, s0: span, axis: null, moved: false, wasPlaying: playing };
    dragging = true; live = false; if (playing) vid.pause();
}
function onMove(e) {
    if (!g) return; var xs = tp(e); e.preventDefault();
    if (xs.length >= 2) {
        if (!g.zoom) g = { zoom: true, d0: Math.abs(xs[0] - xs[1]) || 1, s0: span, wasPlaying: g.wasPlaying };
        span = Math.min(86400, Math.max(20, g.s0 * g.d0 / (Math.abs(xs[0] - xs[1]) || 1))); return;
    }
    if (g.zoom) return;
    if (g.handle) { var t = Math.min(now(), x2t(xs[0])); if (g.handle === 'a') sel.a = Math.min(t, sel.b - 2); else sel.b = Math.max(t, sel.a + 2); frameAt(g.handle === 'a' ? sel.a : sel.b); return; }
    var dx = xs[0] - g.x0, dy = ty(e) - g.y0;
    if (!g.axis && (Math.abs(dx) > 8 || Math.abs(dy) > 8)) g.axis = Math.abs(dx) >= Math.abs(dy) ? 'x' : 'y';
    if (!g.axis) return;
    g.moved = true;
    if (g.axis === 'y') {   // drag up = zoom in, down = zoom out; the watched moment stays put
        span = Math.min(86400, Math.max(20, g.s0 * Math.exp(dy / 120)));
        return;
    }
    pos = Math.min(now(), g.p0 - dx * span / tl.clientWidth);
    frameAt(pos);
}
function frameAt(t) {   // show the picture at moment t while a finger moves (no playback)
    if (loaded && loaded.cam === CAM && t >= loaded.b && t < loaded.e) { seekVideo(t - loaded.b); show(); setBadge('hd'); msg.textContent = ''; }
    else { var p0 = pos; pos = t; showPreview(); pos = p0; }
}
function onUp(e) {
    if (!g) return; var gg = g; g = null; dragging = false;
    if (gg.handle) { frameAt(pos); return; }
    if (gg.zoom) { if (gg.wasPlaying) play(); return; }
    if (!gg.moved && idx) {   // tap: event dot under the finger?
        var x = gg.x0, hit = null;
        idx.events.forEach(function(ev){ if (Math.abs(t2x(ev.ts) - x) < 18) hit = ev; });
        if (hit) { tip(hit); pos = hit.ts - 5; commit(!sel); return; }
    }
    if (gg.axis === 'y') { if (gg.wasPlaying && !sel) play(); return; }   // zoom only: same moment, just resume
    commit(gg.wasPlaying && !sel);
}
tl.addEventListener('touchstart', onDown, { passive: false });
tl.addEventListener('touchmove', onMove, { passive: false });
tl.addEventListener('touchend', onUp); tl.addEventListener('touchcancel', onUp);
tl.addEventListener('mousedown', function(e){ onDown(e); window.addEventListener('mousemove', onMove); window.addEventListener('mouseup', function up(ev){ window.removeEventListener('mousemove', onMove); window.removeEventListener('mouseup', up); onUp(ev); }); });
// Mac Magic Mouse / trackpad: up-down = zoom, left-right = scroll time (like dragging). The axis is
// locked for the whole gesture (until ~250 ms without wheel events), as with one finger on a phone.
var wg = null;
tl.addEventListener('wheel', function(e){
    e.preventDefault();
    if (!wg) {
        if (Math.abs(e.deltaX) < 1 && Math.abs(e.deltaY) < 1) return;
        wg = { axis: Math.abs(e.deltaX) > Math.abs(e.deltaY) ? 'x' : 'y', wasPlaying: playing, t: null };
        if (wg.axis === 'x') { dragging = true; live = false; if (playing) vid.pause(); }
    }
    if (wg.axis === 'y') span = Math.min(86400, Math.max(20, span * Math.exp(e.deltaY / 300)));
    else { pos = Math.min(now(), pos + e.deltaX * span / tl.clientWidth); frameAt(pos); }
    clearTimeout(wg.t);
    wg.t = setTimeout(function(){
        var g = wg; wg = null;
        if (g.axis === 'x') { dragging = false; commit(g.wasPlaying && !sel); }
    }, 250);
}, { passive: false });

var tipT = null, tipEl = document.getElementById('tip');
function tip(ev) {   // bubble over the tapped dot: what happened and when (playback starts 5 s earlier)
    var lbl = EVT[ev.type] || (EV[ev.src] ? EV[ev.src][1] : ev.type);
    tipEl.textContent = lbl + ' · ' + parts(ev.ts).h;
    tipEl.style.left = Math.min(tl.clientWidth - 90, Math.max(90, tl.clientWidth / 2 + 5 * tl.clientWidth / span)) + 'px';
    tipEl.style.display = 'block'; clearTimeout(tipT); tipT = setTimeout(function(){ tipEl.style.display = 'none'; }, 4000);
}

// ---- camera switch: chips or a sideways swipe on the picture ----
function setCam(c) { if (c === CAM) return; CAM = c; loaded = null; if (window.zReset) zReset(); updBtns(); commit(playing); }
document.querySelectorAll('.chip').forEach(function(c){ c.onclick = function(){ setCam(c.dataset.cam); }; });
// Picture gestures:
//  - two fingers = zoom into that spot of the picture (up to 6x); the zoom stays while the timeline
//    moves or the video plays, until double tap, the "1x" button, or another camera;
//  - one finger, NOT zoomed = sideways swipe changes camera; ZOOMED = drags the zoomed picture;
//  - tap = play / pause. On the Mac: wheel over the picture zooms, drag pans when zoomed.
var view = document.getElementById('view'), zoomEl = document.getElementById('zoom'), zoBtn = document.getElementById('zoomOut');
var Z = { s: 1, x: 0, y: 0 }, vg = null, lastTap = 0;
function zApply() {
    var w = view.clientWidth, h = view.clientHeight;
    Z.s = Math.min(6, Math.max(1, Z.s));
    Z.x = Math.min(0, Math.max(w - w * Z.s, Z.x)); Z.y = Math.min(0, Math.max(h - h * Z.s, Z.y));   // no empty edges
    zoomEl.style.transform = Z.s > 1 ? 'translate(' + Z.x + 'px,' + Z.y + 'px) scale(' + Z.s + ')' : '';
    zoBtn.style.display = Z.s > 1.01 ? 'block' : 'none';
    zoBtn.textContent = Z.s.toFixed(1).replace('.', ',') + '×  ✕';
}
function zReset() { Z = { s: 1, x: 0, y: 0 }; zApply(); }
function zAt(cx, cy, s) {   // zoom to scale s keeping the picture point under (cx, cy) in place
    var px = (cx - Z.x) / Z.s, py = (cy - Z.y) / Z.s;
    Z.s = Math.min(6, Math.max(1, s)); Z.x = cx - px * Z.s; Z.y = cy - py * Z.s; zApply();
}
zoBtn.addEventListener('touchend', function(e){ e.stopPropagation(); e.preventDefault(); zReset(); });
zoBtn.addEventListener('click', function(e){ e.stopPropagation(); zReset(); });
function vpt(t) { var r = view.getBoundingClientRect(); return { x: t.clientX - r.left, y: t.clientY - r.top }; }
view.addEventListener('touchstart', function(e){
    var t = e.touches;
    if (t.length >= 2) {
        var a = vpt(t[0]), b = vpt(t[1]);
        vg = { pinch: true, d0: Math.hypot(a.x - b.x, a.y - b.y) || 1, s0: Z.s, moved: true,
               cx: (a.x + b.x) / 2, cy: (a.y + b.y) / 2, px: ((a.x + b.x) / 2 - Z.x) / Z.s, py: ((a.y + b.y) / 2 - Z.y) / Z.s };
    } else if (!vg) {
        var p = vpt(t[0]); vg = { pinch: false, x0: p.x, y0: p.y, zx: Z.x, zy: Z.y, moved: false };
    }
}, { passive: true });
view.addEventListener('touchmove', function(e){
    if (!vg) return; var t = e.touches;
    if (vg.pinch && t.length >= 2) {
        var a = vpt(t[0]), b = vpt(t[1]), cx = (a.x + b.x) / 2, cy = (a.y + b.y) / 2;
        Z.s = Math.min(6, Math.max(1, vg.s0 * Math.hypot(a.x - b.x, a.y - b.y) / vg.d0));
        Z.x = cx - vg.px * Z.s; Z.y = cy - vg.py * Z.s; zApply();   // fingers' midpoint also pans
    } else if (!vg.pinch) {
        var p = vpt(t[0]), dx = p.x - vg.x0, dy = p.y - vg.y0;
        if (Math.abs(dx) > 8 || Math.abs(dy) > 8) vg.moved = true;
        if (Z.s > 1) { Z.x = vg.zx + dx; Z.y = vg.zy + dy; zApply(); }
    }
}, { passive: true });
view.addEventListener('touchend', function(e){
    if (!vg || e.touches.length) return;   // wait for the last finger
    var g = vg; vg = null;
    if (g.pinch) { lastTouch = Date.now(); return; }
    lastTouch = Date.now();
    var p = vpt(e.changedTouches[0]), dx = p.x - g.x0;
    if (!g.moved) {
        if (Date.now() - lastTap < 300 && Z.s > 1) { lastTap = 0; zReset(); togglePlay(); return; }   // double tap: undo the 1st tap's toggle
        lastTap = Date.now(); togglePlay(); return;
    }
    if (Z.s > 1) return;   // zoomed: that was panning
    var i = CAMS.indexOf(CAM);
    if (dx < -60) setCam(CAMS[(i + 1) % CAMS.length]); else if (dx > 60) setCam(CAMS[(i + CAMS.length - 1) % CAMS.length]);
});
view.addEventListener('wheel', function(e){ e.preventDefault(); var p = vpt(e); zAt(p.x, p.y, Z.s * Math.exp(-e.deltaY / 300)); }, { passive: false });
var md = null;
view.addEventListener('mousedown', function(e){ md = { x: e.clientX, y: e.clientY, zx: Z.x, zy: Z.y, moved: false }; });
window.addEventListener('mousemove', function(e){ if (!md) return; var dx = e.clientX - md.x, dy = e.clientY - md.y;
    if (Math.abs(dx) + Math.abs(dy) > 4) md.moved = true; if (Z.s > 1) { Z.x = md.zx + dx; Z.y = md.zy + dy; zApply(); } });
window.addEventListener('mouseup', function(){ if (md && md.moved) lastTouch = Date.now(); md = null; });
window.addEventListener('resize', function(){ zReset(); });
// Tap/click anywhere on the picture = pause / play (no aiming at the small button). Mouse on the Mac
// gets 'click'; on touch screens the touchend above already handled it, so the click is skipped.
var lastTouch = 0;
function togglePlay() { if (playing) pause(); else { live = false; commit(true); } }
view.addEventListener('click', function(){ if (Date.now() - lastTouch > 700) togglePlay(); });

// ---- buttons ----
// Previous / next event (all cameras): playback starts 5 s before it, as with a tap on its pin.
function evJump(dir) {
    if (!idx || !idx.events.length) return;
    var best = null, t = now();
    idx.events.forEach(function(ev){
        var at = ev.ts - 5;
        if (ev.ts > t) return;
        if (dir < 0 ? at < pos - 2 && (!best || at > best.ts - 5) : at > pos + 2 && (!best || at < best.ts - 5)) best = ev;
    });
    if (!best) return;
    live = false; pos = best.ts - 5; tip(best); commit(!sel);
}
document.getElementById('bPrevEv').onclick = function(){ evJump(-1); };
document.getElementById('bNextEv').onclick = function(){ evJump(1); };
function jump(d) { live = false; pos = Math.min(now(), pos + d); commit(playing || true); }
document.getElementById('bBack').onclick = function(){ jump(-10); };
document.getElementById('bFwd').onclick = function(){ jump(10); };
document.getElementById('bPlay').onclick = function(){ if (playing) pause(); else { live = false; commit(true); } };
document.getElementById('bLive').onclick = goLive;
function goLive() {   // newest finished HD segment of this camera, playing on
    loadIndex(function(){
        var bl = idx.cams[CAM].blocks, last = bl.length ? bl[bl.length - 1] : null;
        live = true; loaded = null; pos = last ? Math.max(last[0], last[1] - 12) : now() - 15; span = Math.min(span, 600);
        commit(true); updBtns();
    });
}
document.getElementById('bExp').onclick = function(){
    pause(); live = false;
    var b = Math.min(now() - 12, pos + 15); sel = { a: b - 30, b: b };
    document.getElementById('ctl').style.display = 'none'; document.getElementById('sel').style.display = 'grid';
    if (span > 300) span = 120;
};
function closeSel() { allReset(); goReset(); sel = null; document.getElementById('ctl').style.display = ''; document.getElementById('sel').style.display = 'none'; }
document.getElementById('bCancel').onclick = closeSel;
// Something to download in [a, b]: HD, or preview frames (the server then makes a video of them).
// Without this check an empty range would open the server's 404 page.
function hasHd(cam, a, b) { var c = idx && idx.cams[cam]; return !!(c && (c.blocks.some(function(x){ return x[1] > a && x[0] < b; })
                                                                      || c.prev.some(function(r){ return r[1] > a && r[0] < b; }))); }
var noteT = null;
function note(t) { msg.textContent = t; clearTimeout(noteT); noteT = setTimeout(function(){ if (msg.textContent === t) msg.textContent = ''; }, 3500); }
// Download = fetch the MP4(s) here, then the system share sheet ("Save video" / Files) on iPhone/iPad
// and ordinary blob downloads elsewhere. NEVER navigate to the file: in the home-screen web app iOS
// would open it in the app's own window, with no way back to TymOS (16.12).
// Safari wants a fresh tap for the share sheet after the downloads, so the button may turn into "Zapisz".
// "Pobierz" = this camera; "Wszystkie" = the same range from every camera, as separate files.
function mkExport(btn, tEl, label, camsOf) {
    var files = null;
    function reset() { files = null; btn.disabled = false; btn.classList.remove('save'); tEl.textContent = label; tEl.style.display = ''; }
    function askTap() { btn.disabled = false; btn.classList.add('save'); tEl.textContent = 'Zapisz' + (files.length > 1 ? ' ' + files.length : ''); tEl.style.display = 'inline'; }
    function save() {
        if (navigator.canShare && navigator.canShare({ files: files })) {
            navigator.share({ files: files }).then(closeSel, function(e){
                if (e && (e.name === 'NotAllowedError' || e.name === 'AbortError')) askTap(); else closeSel();
            });
            return;
        }
        files.forEach(function(f, i){ setTimeout(function(){
            var u = URL.createObjectURL(f), a = document.createElement('a');
            a.href = u; a.download = f.name; document.body.appendChild(a); a.click(); a.remove();
            setTimeout(function(){ URL.revokeObjectURL(u); }, 60000);
        }, i * 700); });
        setTimeout(closeSel, files.length * 700);
    }
    btn.onclick = function(){
        if (files) { btn.disabled = true; save(); return; }
        var from = Math.floor(sel.a), to = Math.ceil(sel.b);
        var cams = camsOf().filter(function(c){ return hasHd(c, sel.a, sel.b); });
        if (!cams.length) { note('Brak nagrania w tym zakresie'); return; }
        btn.disabled = true; tEl.style.display = 'inline'; tEl.textContent = '…';
        var err = '';
        Promise.all(cams.map(function(c){
            return fetch('api.php?action=rec_export&cam=' + c + '&from=' + from + '&to=' + to).then(function(r){
                if (!r.ok) return r.json().then(function(j){ err = j && j.error || ''; return null; }, function(){ return null; });
                var m = /filename="([^"]+)"/.exec(r.headers.get('Content-Disposition') || '');
                return r.blob().then(function(b){ return new File([b], m ? m[1] : 'TymOS-' + c + '.mp4', { type: 'video/mp4' }); });
            }, function(){ err = 'brak połączenia z TymOS'; return null; });
        })).then(function(list){
            files = list.filter(Boolean);
            if (!files.length) { reset(); note(err ? 'Nie udało się: ' + err : 'Brak nagrania w tym zakresie'); return; }
            save();
        });
    };
    return reset;
}
var bAll = document.getElementById('bAll');
var goReset = mkExport(document.getElementById('bGo'), document.getElementById('bGoT'), 'Pobierz', function(){ return [CAM]; });
var allReset = mkExport(bAll, document.getElementById('bAllT'), 'Wszystkie', function(){ return CAMS; });

// iOS blocks autoplay WITH sound outside a touch: start muted (autoplay allowed), and the first touch
// or click anywhere turns the sound on (that touch is the user gesture iOS requires).
vids.forEach(function(v){ v.muted = true; });
function unmuteOnce() { vids.forEach(function(v){ v.muted = false; }); document.getElementById('mute').style.display = 'none';
    document.removeEventListener('touchend', unmuteOnce, true); document.removeEventListener('click', unmuteOnce, true); }
document.addEventListener('touchend', unmuteOnce, true); document.addEventListener('click', unmuteOnce, true);

window.addEventListener('resize', resize);
setInterval(function(){ loadIndex(); }, 10000);
resize(); updBtns();
if (T0) loadIndex(function(){ live = false; pos = T0 - 5; draw(); commit(true); });
else loadIndex(goLive);
})();
</script>
</body>
</html>
