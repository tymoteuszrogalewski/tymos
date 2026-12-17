<?php
/**
 * Dostep — urzadzenia, ktore widza TymOS (jak lista maszyn w Tailscale). Model i bramka: inc/auth.inc.php.
 *
 *   - Oczekujace (gora, zolte): nowe urzadzenie pokazuje u siebie 4-cyfrowy kod; porownaj go z kodem
 *     tutaj, nadaj nazwe i role, Zatwierdz. Odrzuc = usuniecie prosby (urzadzenie moze poprosic znowu).
 *   - Zatwierdzone: nazwa, rola (admin = wszystko, kiosk = bez panelu admina), Dzwieki = glosowki, dzwonek,
 *     pralka i kolo "aktywuj dzwiek" (tylko iPad). Odlacz = urzadzenie wraca do ekranu z kodem.
 *   - "Link z Telegrama" = sesje tymczasowe z linku "Odbierz w TymOS" (same znikaja).
 * Lista rysowana w JS z api auth_list co 3 s (nowa prosba pojawia sie sama); nie przerysowuje sie,
 * gdy edytujesz pole.
 */
?>
<style>
.acc-boot{background:#3a2f10;color:#ffd166;border-radius:8px;padding:10px 12px;margin:4px 0 12px;font-size:13px;
          display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.acc-row{display:flex;align-items:center;gap:10px;padding:10px 2px;border-bottom:1px solid rgba(255,255,255,0.06);flex-wrap:wrap}
.acc-row:last-child{border-bottom:none}
.acc-row.pending{background:rgba(255,193,7,0.08);border-radius:8px;padding:12px 8px;margin-bottom:8px}
.acc-code{font:700 28px ui-monospace,Menlo,monospace;letter-spacing:6px;color:#ffd166;flex:0 0 auto}
.acc-mid{flex:1;min-width:180px}
.acc-name{background:#2a2a2a;border:1px solid #3a3a3a;border-radius:6px;color:#e1e1e1;padding:6px 8px;font-size:14px;width:100%;box-sizing:border-box}
.acc-meta{font-size:11px;color:#777;margin-top:4px;line-height:1.4;word-break:break-word}
.acc-me{color:#4fc3f7;font-weight:600}
.acc-sel{background:#2a2a2a;border:1px solid #3a3a3a;border-radius:6px;color:#e1e1e1;padding:6px;font-size:13px}
.acc-chk{font-size:13px;color:#bbb;display:flex;align-items:center;gap:5px;cursor:pointer;user-select:none}
.acc-btn{border:none;border-radius:6px;padding:7px 14px;font-size:13px;cursor:pointer;-webkit-tap-highlight-color:transparent}
.acc-ok{background:#2e7d32;color:#fff}
.acc-del{background:#2a2a2a;color:#ff8a80}
.acc-boot .acc-btn{background:#5a4a1a;color:#ffd166}
.acc-err{color:#ff8a80;font-size:12px;min-height:14px}
.acc-h{font-size:12px;color:#888;margin:14px 0 2px;text-transform:uppercase;letter-spacing:.5px}
</style>

<div class="card-title">Dostęp</div>
<div id="accBox"><div class="acc-meta">Ładowanie…</div></div>
<div class="acc-err" id="accErr"></div>

<script>
(function(){
  var box = document.getElementById('accBox');
  if (!box || box.getAttribute('data-init')) return;
  box.setAttribute('data-init', '1');
  var last = '', roles = {};

  function esc(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function ago(t, now){
    if (!t) return 'nigdy';
    var s = now - t;
    if (s < 90) return 'teraz';
    if (s < 3600) return Math.round(s / 60) + ' min temu';
    if (s < 172800) return Math.round(s / 3600) + ' h temu';
    return Math.round(s / 86400) + ' dni temu';
  }
  function roleSel(cur){
    var h = '<select class="acc-sel" data-f="role">';
    for (var k in roles) h += '<option value="' + k + '"' + (k === cur ? ' selected' : '') + '>' + esc(roles[k]) + '</option>';
    return h + '</select>';
  }
  function row(d, now){
    var p = d.status === 'pending';
    var meta = (d.me ? '<span class="acc-me">to urządzenie</span> · ' : '')
      + (p ? 'prosi od ' + ago(d.created, now) : 'widziane ' + ago(d.seen, now))
      + (d.expires ? ' · wygasa za ' + Math.max(1, Math.round((d.expires - now) / 60)) + ' min' : '')
      + ' · ' + esc(d.ip) + '<br>' + esc(d.ua);
    return '<div class="acc-row' + (p ? ' pending' : '') + '" data-id="' + d.id + '">'
      + (p ? '<div class="acc-code">' + esc(d.code) + '</div>' : '')
      + '<div class="acc-mid"><input class="acc-name" data-f="name" value="' + esc(d.name) + '" maxlength="64">'
      + '<div class="acc-meta">' + meta + '</div></div>'
      + roleSel(d.role)
      + '<label class="acc-chk"><input type="checkbox" data-f="alerts"' + (d.alerts ? ' checked' : '') + '> Dźwięki</label>'
      + (p ? '<button class="acc-btn acc-ok" data-op="approve">Zatwierdź</button>'
           + '<button class="acc-btn acc-del" data-op="delete">Odrzuć</button>'
           : '<button class="acc-btn acc-del" data-op="delete">Odłącz</button>')
      + '</div>';
  }
  function render(d){
    roles = d.roles || {};
    var pend = [], ok = [], tmp = [], h = '';
    d.devices.forEach(function(x){ (x.status === 'pending' ? pend : (x.expires ? tmp : ok)).push(x); });
    if (d.bootstrap > 0) {
      h += '<div class="acc-boot">Nowe urządzenia są akceptowane automatycznie jeszcze '
        + (d.bootstrap > 86400 ? Math.round(d.bootstrap / 86400) + ' dni' : Math.max(1, Math.round(d.bootstrap / 3600)) + ' h')
        + '. <button class="acc-btn" data-op="bootstrap_off">Wyłącz teraz</button></div>';
    }
    if (pend.length) h += '<div class="acc-h">Prośby o dostęp — porównaj kod</div>' + pend.map(function(x){ return row(x, d.now); }).join('');
    h += '<div class="acc-h">Urządzenia</div>' + (ok.length ? ok.map(function(x){ return row(x, d.now); }).join('') : '<div class="acc-meta">brak</div>');
    if (tmp.length) h += '<div class="acc-h">Link z Telegrama (tymczasowe)</div>' + tmp.map(function(x){ return row(x, d.now); }).join('');
    box.innerHTML = h;
  }
  function load(force){
    if (!document.getElementById('accBox')) { clearInterval(window.accTimer); return; }
    var a = document.activeElement;
    if (!force && a && box.contains(a) && (a.tagName === 'INPUT' || a.tagName === 'SELECT')) return;   // editing
    $.getJSON('api.php?action=auth_list&_=' + Date.now(), function(d){
      if (!d || !d.ok) return;
      var key = JSON.stringify([d.devices, d.bootstrap > 0]);
      if (!force && key === last) return;
      last = key;
      render(d);
    });
  }
  function send(data){
    $('#accErr').text('');
    $.post('api.php', $.extend({action: 'auth_set'}, data), function(r){
      if (!r || !r.ok) $('#accErr').text((r && r.error) || 'Błąd zapisu');
      load(true);
    }, 'json').fail(function(){ $('#accErr').text('Błąd zapisu'); });
  }
  function fields(el){
    var $r = $(el).closest('.acc-row');
    return {id: $r.data('id'), name: $r.find('[data-f=name]').val(), role: $r.find('[data-f=role]').val(),
            alerts: $r.find('[data-f=alerts]').prop('checked') ? 1 : 0};
  }

  $(box).on('click', '[data-op]', function(){
    var op = this.getAttribute('data-op');
    if (op === 'bootstrap_off') { send({op: op}); return; }
    var f = fields(this);
    if (op === 'delete') {
      var me = $(this).closest('.acc-row').find('.acc-me').length;
      if (!confirm(me ? 'Odłączyć TO urządzenie? Zobaczysz ekran z kodem.' : 'Odłączyć „' + f.name + '”?')) return;
      send({op: 'delete', id: f.id});
      return;
    }
    send($.extend({op: op}, f));
  });
  // Approved devices save on change; pending ones wait for "Zatwierdz".
  $(box).on('change', '.acc-row:not(.pending) [data-f]', function(){ send($.extend({op: 'update'}, fields(this))); });

  load(true);
  if (window.accTimer) clearInterval(window.accTimer);
  window.accTimer = setInterval(load, 3000);
  if (typeof cardOnUnload === 'function') cardOnUnload(function(){ clearInterval(window.accTimer); window.accTimer = null; });
})();
</script>
