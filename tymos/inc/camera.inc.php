<?php
/**
 * inc/camera.inc.php — player WebRTC (WHEP) na go2rtc.
 *
 * Byl tu tez `camera_render_hls()` — usuniety 2026-09-02, bo nie wolal go zaden panel ani karta.
 * Razem z nim poszly streamy `parking_tiny` i `doorbell_tiny` (go2rtc.yaml + `$go2rtc_valid`
 * w api.php) — istnialy tylko dla niego i oba transkodowaly. Martwy player
 * nosil te same bledy cyklu zycia, co ten uzywany — listener `visibilitychange` rejestrowany
 * w closure i nigdy nie zdejmowany — czyli byl pulapka dla kazdego, kto by go kiedys odkopal.
 */

/**
 * WebRTC (WHEP) player — dla kamer wymagających niskiej latencji.
 *
 * $switch = lista streamow do PASKA MINIATUR na dole kadru (pusta = pojedyncza kamera, jak dotad).
 * Pierwszy element musi byc rowny $stream — od niego bierze sie id elementu (`cam_<stream>`),
 * ktore zostaje STALE mimo przelaczania kamer, zeby nakladki (alarm, ostrzezenia, glosnik)
 * i `window.cam_<stream>_listen` dzialaly bez zmian.
 *
 * Kafel moze wskazywac na `_hd` (np. `basen_hd` — slaba kamerka, w SD nic nie widac): otwiera
 * wtedy od razu HD, a przycisk SD/HD dziala jak zwykle.
 */
function camera_render(string $stream, string $title = '', bool $twoWayAudio = false, array $switch = []): void
{
    // Snapshot: PHP endpoint with no-cache headers, fetched ONLY via fetch+blob+objectURL in
    // refreshPoster() below, never through the <video poster> attribute (WebKit caches a poster URL
    // in memory for the tab's lifetime, ignoring no-store). The attribute used to be here as well
    // and downloaded the same file a second time on every start — ~100 kB wasted over VPN.
    $id       = 'cam_' . preg_replace('/[^a-z0-9]/', '_', $stream);
    $loadId   = $id . '_load';
    $pcVar    = $id . '_pc';
    ?>
<?php if ($title): ?>
<div class="card-title"><?= htmlspecialchars($title) ?></div>
<?php endif; ?>
<div style="position:relative;width:100%;background:#000;overflow:hidden;border-radius:12px;">
  <video id="<?= $id ?>" autoplay muted playsinline
         style="position:absolute;top:0;left:0;width:100%;height:100%;display:block;object-fit:contain;z-index:1;"></video>
  <div id="<?= $loadId ?>" style="position:absolute;inset:0;z-index:2;display:flex;align-items:center;justify-content:center;pointer-events:none;transition:opacity 0.4s;">
    <span style="color:rgba(255,255,255,0.95);font-size:20px;font-weight:500;padding:8px 18px;background:rgba(0,0,0,0.65);border-radius:10px;text-shadow:0 1px 4px rgba(0,0,0,0.9);">Loading...</span>
  </div>
</div>
<script>
tymosCameraInit(<?= json_encode([
    'id'     => $id,
    'loadId' => $loadId,
    'pcVar'  => $pcVar,
    'twoWay' => $twoWayAudio,
    'stream' => $stream,
    'tiles'  => array_values($switch),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
</script>
    <?php
}
