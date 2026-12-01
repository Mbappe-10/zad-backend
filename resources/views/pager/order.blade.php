<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex"><meta name="theme-color" content="#F6691E">
<title>طلبك رقم {{ $o['order_no'] }} — {{ $o['store_name'] }}</title>
<style>
  *{box-sizing:border-box} html,body{margin:0;height:100%}
  body{font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;background:#0B1B3A;color:#fff;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:24px;transition:background .4s}
  .logo{width:68px;height:68px;border-radius:20px;background:#fff;object-fit:cover;margin-bottom:10px}
  .store{font-size:17px;font-weight:800;opacity:.85}
  .lbl{margin-top:26px;font-size:16px;opacity:.7}
  .no{font-size:128px;font-weight:900;line-height:1;margin:6px 0 4px;letter-spacing:-2px}
  .st{display:inline-flex;align-items:center;gap:10px;background:rgba(255,255,255,.1);border-radius:40px;padding:10px 20px;font-size:19px;font-weight:800}
  .dot{width:12px;height:12px;border-radius:50%;background:#F6691E;animation:p 1.4s infinite}
  @keyframes p{0%{box-shadow:0 0 0 0 rgba(246,105,30,.7)}100%{box-shadow:0 0 0 14px rgba(246,105,30,0)}}
  .eta{margin-top:14px;font-size:15px;opacity:.75}
  .btn{margin-top:28px;border:0;border-radius:16px;padding:16px 22px;font-size:17px;font-weight:900;background:#F6691E;color:#fff;width:100%;max-width:360px;cursor:pointer}
  .btn.on{background:rgba(255,255,255,.12)}
  .hint{margin-top:10px;font-size:13px;opacity:.6;max-width:340px;line-height:1.6}
  a{color:#FFD2B3}
  body.ready{background:#F6691E;animation:flash 1s 6}
  @keyframes flash{50%{background:#FF9A57}}
  body.ready .st{background:#fff;color:#F6691E}
  body.ready .dot{display:none}
  .done{display:none;font-size:30px;font-weight:900;margin-top:16px}
  body.ready .done{display:block}
  body.ready .eta,body.ready .btn,body.ready .hint{display:none}
</style>
</head>
<body class="{{ $o['status'] === 'ready' ? 'ready' : '' }}">
  @if($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
  <div class="store">{{ $o['store_name'] }}</div>
  <div class="lbl">رقم طلبك</div>
  <div class="no">{{ $o['order_no'] }}</div>
  <div class="st"><span class="dot"></span><span id="st">{{ $o['status'] === 'ready' ? 'طلبك جاهز' : ($o['status'] === 'collected' ? 'تم الاستلام' : 'يتجهّز الحين') }}</span></div>
  <div class="done">🎉 تفضّل استلمه من الكاونتر</div>
  <div class="eta" id="eta"></div>
  <button class="btn" id="arm">🔔 نبّهني لما يجهز</button>
  <div class="hint">اضغط الزر، وخلّ هالصفحة مفتوحة والجوال على الطاولة. يرن أول ما يجهز طلبك. لو قفلت الشاشة أو فتحت تطبيق ثاني ما يرن، وبيوصلك تنبيه واتساب إذا عطيت الكاشير رقمك.</div>
  <div class="hint" style="margin-top:22px"><a href="{{ $receiptUrl }}">عرض الفاتورة</a></div>
<script>
(function () {
  var status = @json($o['status']), eta = @json($o['eta_at']), statusUrl = @json(url('/o/'.$token.'/status'));
  var ctx = null, armed = false, rang = false, wake = null;
  function tick() {
    if (!eta || status !== 'preparing') { document.getElementById('eta').textContent = ''; return; }
    var s = Math.round((new Date(eta) - new Date()) / 1000);
    document.getElementById('eta').textContent = s > 0 ? ('الوقت المتوقع: ' + Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0')) : 'قرب يجهز…';
  }
  function beep() {
    if (!ctx) return;
    for (var i = 0; i < 6; i++) {
      var o = ctx.createOscillator(), g = ctx.createGain(), t = ctx.currentTime + i * 0.45;
      o.frequency.value = i % 2 ? 1318 : 988; o.connect(g); g.connect(ctx.destination);
      g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.6, t + 0.02); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.38);
      o.start(t); o.stop(t + 0.4);
    }
  }
  function ready() {
    document.body.className = 'ready'; document.getElementById('st').textContent = 'طلبك جاهز';
    if (rang) return; rang = true;
    beep(); setTimeout(beep, 3200);
    if (navigator.vibrate) navigator.vibrate([400, 200, 400, 200, 800]);
    try { if (window.Notification && Notification.permission === 'granted') new Notification('طلبك رقم ' + @json($o['order_no']) + ' جاهز', { body: @json($o['store_name']) }); } catch (e) {}
    document.title = '🔔 طلبك جاهز!';
  }
  // Any touch on the page arms the alarm: browsers only allow sound after the
  // visitor touches the page once, and the screen is kept awake from then on.
  async function arm() {
    var b = document.getElementById('arm');
    if (armed) return;
    try { ctx = ctx || new (window.AudioContext || window.webkitAudioContext)(); await ctx.resume(); var o = ctx.createOscillator(), g = ctx.createGain(); g.gain.value = 0.0001; o.connect(g); g.connect(ctx.destination); o.start(); o.stop(ctx.currentTime + 0.05); } catch (e) {}
    try { if (window.Notification && Notification.permission === 'default') await Notification.requestPermission(); } catch (e) {}
    try { if ('wakeLock' in navigator) wake = await navigator.wakeLock.request('screen'); } catch (e) {}
    armed = true; b.textContent = '✅ التنبيه شغّال — خلّ الصفحة مفتوحة'; b.className = 'btn on';
  }
  document.addEventListener('pointerdown', arm, { once: true });
  // The screen lock is dropped when the visitor leaves the page; take it again on return.
  document.addEventListener('visibilitychange', async function () {
    if (armed && document.visibilityState === 'visible' && 'wakeLock' in navigator) { try { wake = await navigator.wakeLock.request('screen'); } catch (e) {} }
    if (document.visibilityState === 'visible' && status !== 'ready') poll();
  });
  document.getElementById('arm').onclick = async function () { await arm(); };
  async function poll() {
    try {
      var r = await fetch(statusUrl, { cache: 'no-store' }); var j = await r.json();
      status = j.data.status;
      if (status === 'ready') ready();
      if (status === 'collected') { document.getElementById('st').textContent = 'تم الاستلام — بالعافية'; document.body.className = ''; return; }
    } catch (e) {}
    setTimeout(poll, document.hidden ? 6000 : 3000);
  }
  if (status === 'ready') ready();
  setInterval(tick, 1000); tick(); poll();
})();
</script>
</body>
</html>
