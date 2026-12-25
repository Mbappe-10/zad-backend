<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex"><meta name="theme-color" content="#0B1B3A">
<title>شاشتك في جوالك — {{ $storeName }}</title>
<style>
  :root{--o:#F6691E;--navy:#0B1B3A;--g:#1BAA4B;--ink:#14151C;--mut:#7A8090;--line:#E8EAF0}
  *{box-sizing:border-box;margin:0;padding:0}
  html,body{height:100%}
  body{font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;background:#F4F5F8;color:var(--ink);-webkit-tap-highlight-color:transparent}
  .v{display:none;min-height:100%;flex-direction:column}
  .v.on{display:flex}
  .hd{padding:calc(env(safe-area-inset-top) + 22px) 20px 18px;background:linear-gradient(160deg,var(--navy),#16306a);color:#fff}
  .sh{display:flex;align-items:center;gap:12px}
  .lg{width:46px;height:46px;border-radius:14px;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;color:var(--navy);font-weight:900;font-size:18px;flex:none}
  .lg img{width:100%;height:100%;object-fit:contain}
  .sh b{font-size:17px;display:block} .sh small{font-size:12.5px;opacity:.7}
  .live{margin-top:12px;display:inline-flex;align-items:center;gap:7px;font-size:12.5px;font-weight:800;background:rgba(255,255,255,.12);border-radius:999px;padding:6px 11px}
  .live i{width:7px;height:7px;border-radius:50%;background:#4ade80;animation:blink 1.2s infinite}
  @keyframes blink{50%{opacity:.3}}
  .intro{align-items:center;justify-content:center;text-align:center;padding:30px 24px;background:linear-gradient(170deg,var(--navy),#16306a);color:#fff}
  .intro .lg{width:84px;height:84px;border-radius:24px;font-size:30px;margin:0 auto 16px}
  .intro h1{font-size:24px} .intro p{opacity:.8;font-size:15px;line-height:1.8;margin-top:8px}
  .big{margin-top:26px;border:0;border-radius:18px;padding:17px 26px;background:var(--o);color:#fff;font:900 18px inherit;font-family:inherit;width:100%;max-width:320px;cursor:pointer;box-shadow:0 10px 30px rgba(246,105,30,.4)}
  .intro .fine{margin-top:18px;font-size:12.5px;opacity:.6;line-height:1.7}
  .body{flex:1;padding:12px 16px 8px}
  .empty{color:var(--mut);text-align:center;padding:50px 20px;line-height:1.9;font-size:15px}
  .it{display:flex;align-items:center;gap:12px;background:#fff;border-radius:16px;padding:11px 12px;margin-bottom:8px;box-shadow:0 2px 8px rgba(11,27,58,.04)}
  .it.new{animation:pin .55s cubic-bezier(.2,.9,.3,1.3)}
  .it.chg{animation:bump .6s}
  @keyframes pin{from{opacity:0;transform:translateX(40px) scale(.95)}}
  @keyframes bump{35%{background:#FFF1E6}}
  .th{width:46px;height:46px;border-radius:12px;background:#F6F1E8;flex:none;display:flex;align-items:center;justify-content:center;overflow:hidden;font-size:20px}
  .th img{width:100%;height:100%;object-fit:contain}
  .it div.n{flex:1;min-width:0} .it b{display:block;font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .it em{font-style:normal;color:var(--mut);font-size:12.5px} .it strong{font-size:15.5px;white-space:nowrap}
  .tot{background:#fff;border-top:1px solid var(--line);padding:12px 18px calc(env(safe-area-inset-bottom) + 16px);position:sticky;bottom:0}
  .tot div{display:flex;justify-content:space-between;font-size:13.5px;color:var(--mut);margin:2px 0}
  .tot .t{font-size:23px;font-weight:900;color:var(--ink);margin-top:6px}
  .tot .note{display:block;text-align:center;font-size:12px;margin-top:8px}
  .toast{position:fixed;top:calc(env(safe-area-inset-top) + 10px);left:12px;right:12px;background:var(--ink);color:#fff;border-radius:16px;padding:11px 14px;font-size:14px;font-weight:800;transform:translateY(-140%);transition:transform .4s cubic-bezier(.2,.9,.3,1.2);z-index:9}
  .toast.on{transform:none}
  .paid .hd{background:linear-gradient(160deg,#0f7a37,var(--g))}
  .ok{width:58px;height:58px;border-radius:50%;background:#fff;color:var(--g);display:flex;align-items:center;justify-content:center;font-size:32px;font-weight:900;margin-bottom:10px;animation:pop .6s cubic-bezier(.2,1.6,.4,1)}
  @keyframes pop{from{transform:scale(0)}}
  .tabs{display:flex;background:#fff;border-bottom:1px solid var(--line);position:sticky;top:0;z-index:2}
  .tabs button{flex:1;border:0;background:none;font:800 13px inherit;font-family:inherit;color:var(--mut);padding:13px 2px;border-bottom:3px solid transparent}
  .tabs button.on{color:var(--o);border-color:var(--o)}
  .pane{display:none;padding:18px 16px}
  .pane.on{display:block}
  .card{background:#fff;border-radius:18px;padding:18px;box-shadow:0 2px 10px rgba(11,27,58,.05)}
  .pg{text-align:center} .pg .num{font-size:88px;font-weight:900;color:var(--o);line-height:1.05;margin:6px 0}
  .pg p{color:var(--mut);font-size:14px;line-height:1.8}
  .eta{display:inline-block;margin-top:8px;font-weight:800;background:#FFF3EA;color:var(--o);border-radius:999px;padding:7px 14px;font-size:14px}
  .armed{margin-top:12px;font-size:13px;font-weight:800;color:var(--g)}
  .r{display:flex;justify-content:space-between;font-size:14px;margin:6px 0} .r.t{font-weight:900;font-size:16px;border-top:1px dashed #D5D8E0;padding-top:10px;margin-top:10px}
  .btn{display:block;text-align:center;margin-top:14px;border-radius:14px;padding:14px;background:var(--navy);color:#fff;text-decoration:none;font-weight:900;font-size:15px}
  .btn.o{background:var(--o)}
  .loy{background:linear-gradient(150deg,var(--navy),#23418a);color:#fff}
  .stamps{display:grid;grid-template-columns:repeat(5,1fr);gap:8px;margin-top:14px}
  .stamps i{aspect-ratio:1;border-radius:50%;border:2px dashed rgba(255,255,255,.35);display:flex;align-items:center;justify-content:center;font-style:normal;font-size:18px}
  .stamps i.f{border:0;background:var(--o)}
  .stamps i.n{animation:stamp .8s cubic-bezier(.2,1.6,.4,1)}
  @keyframes stamp{from{transform:scale(2.2) rotate(-30deg);opacity:0}}
  .ring{position:fixed;inset:0;background:var(--g);color:#fff;display:none;flex-direction:column;align-items:center;justify-content:center;text-align:center;z-index:10;animation:fl .8s infinite;padding:24px}
  .ring.on{display:flex}
  @keyframes fl{50%{background:#0E7C33}}
  .ring .bell{font-size:72px;animation:shake .5s infinite}
  @keyframes shake{25%{transform:rotate(-14deg)}75%{transform:rotate(14deg)}}
  .ring b{font-size:28px;margin-top:8px} .ring .n{font-size:96px;font-weight:900;line-height:1.1}
  .ring button{margin-top:20px;border:0;border-radius:18px;padding:16px 26px;background:#fff;color:var(--g);font:900 18px inherit;font-family:inherit}
  .dn{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin-top:24px} .dn button{border:1px solid rgba(255,255,255,.35);background:none;color:#fff;border-radius:14px;padding:12px 16px;font:800 14px inherit;font-family:inherit}
  .more{margin:4px 16px 26px;border:0;border-radius:16px;padding:16px;background:var(--o);color:#fff;font:900 16px inherit;font-family:inherit}
  .msg{align-items:center;justify-content:center;text-align:center;padding:30px}
  .msg h2{font-size:21px;margin-bottom:8px} .msg p{color:var(--mut);line-height:1.8}
</style>
</head>
<body>
<div class="toast" id="toast"></div>

<div class="v intro on" id="vIntro">
  <div class="lg">@if($logo)<img src="{{ $logo }}" alt="">@else{{ mb_substr($storeName, 0, 1) }}@endif</div>
  <h1>شاشتك في جوالك</h1>
  <p>{{ $storeName }} — {{ $stationName }}<br>شوف طلبك وهو ينضاف، وبعد الدفع فاتورتك وبيجرك وبطاقة ولائك هنا.</p>
  <button class="big" id="go" type="button">اعرض طلبي</button>
  <div class="fine">بدون تطبيق ولا تسجيل. الصفحة تعرض طلبك أنت بس.</div>
</div>

<div class="v" id="vLive">
  <div class="hd"><div class="sh"><div class="lg">@if($logo)<img src="{{ $logo }}" alt="">@else{{ mb_substr($storeName, 0, 1) }}@endif</div><div><b>{{ $storeName }}</b><small>{{ $stationName }}</small></div></div>
    <div class="live"><i></i>طلبك مباشر — أي إضافة تطلع هنا</div></div>
  <div class="body" id="lines"></div>
  <div class="tot">
    <div><span>قبل الضريبة</span><span id="sub">0.00</span></div>
    <div id="discRow" style="display:none"><span>الخصم</span><span id="disc">0.00</span></div>
    <div><span>الضريبة ١٥٪</span><span id="vat">0.00</span></div>
    <div class="t"><span>الإجمالي</span><span id="total">0.00 ر.س</span></div>
    <span class="note">راجع طلبك، ولو فيه غلط قول للكاشير قبل الدفع</span>
  </div>
</div>

<div class="v paid" id="vPaid">
  <div class="hd"><div class="ok">✓</div><b style="font-size:20px">تم الدفع — شكراً لك</b><div id="paidHow" style="font-size:13px;opacity:.85;margin-top:4px"></div></div>
  <div class="tabs" id="tabs"></div>
  <div class="pane" id="pPager"><div class="card pg"><p>رقم طلبك</p><div class="num" id="ordNo"></div><span class="eta" id="eta"></span>
    <p style="margin-top:12px">خلّ الصفحة مفتوحة، يرن جوالك ويهتز أول ما يجهز طلبك.</p><div class="armed" id="armed">● التنبيه شغّال</div></div></div>
  <div class="pane" id="pReceipt"><div class="card" id="rc"></div></div>
  <div class="pane" id="pLoyal"><div class="card loy" id="ly"></div></div>
  <div class="pane" id="pNext"><div class="card" style="text-align:center"><b style="font-size:17px">المرة الجاية اطلب من جوالك</b><p style="color:var(--mut);margin:8px 0;line-height:1.8">اختر من المنيو وأنت داخل، وادفع عند الكاشير برقم طلبك. بدون طابور.</p><a class="btn o" id="selfLink" href="#">افتح المنيو</a></div></div>
  @if($orderEnds)<button class="more" id="more" type="button">طلب جديد؟ اعرض طلبي</button>@endif
</div>

@if($orderEnds)
<div class="v intro" id="vWait">
  <div class="lg">@if($logo)<img src="{{ $logo }}" alt="">@else{{ mb_substr($storeName, 0, 1) }}@endif</div>
  <h1>في عميل قبلك، انتظر دورك 🙏</h1>
  <p>أول ما يخلص، جوالك يتصل بالكاشير لحاله.<br>خلّ الصفحة مفتوحة.</p>
  <div class="live"><i></i>ننتظر دورك</div>
  <div class="dn"><button id="mine" type="button">هذا طلبي أنا</button></div>
  <div class="fine">اضغطه بس لو الطلب المفتوح عند الكاشير لك.</div>
</div>
<div class="v intro" id="vDone">
  <div class="lg">@if($logo)<img src="{{ $logo }}" alt="">@else{{ mb_substr($storeName, 0, 1) }}@endif</div>
  <h1>بالعافية عليك 🧡</h1>
  <p id="doneP"></p>
  <button class="big" id="next" type="button">اعرض طلبي</button>
  <div class="fine">عندك طلب جديد؟ اضغط الزر، وكل منتج يضيفه الكاشير يطلع لك هنا مباشرة.</div>
  <div class="dn" id="doneL"></div>
</div>
@endif

<div class="v msg" id="vMsg"><div><h2 id="msgT"></h2><p id="msgP"></p><button class="big" id="again" type="button">اعرض طلبي من جديد</button></div></div>

<div class="ring" id="ring"><div class="bell">🔔</div><b>طلبك جاهز!</b><div class="n" id="ringNo"></div><span>تفضل استلمه من الكاونتر</span><button id="got" type="button">🔕 استلمت</button></div>

@include('pager._alarm')
@include('pager._review')
<script>
(function () {
  var TOKEN = @json($token), TONE = @json($tone), ENDS = @json($orderEnds);
  var API = '/api/v1/mirror/' + TOKEN;
  var KEY_NAME = 'zad_mirror_key';
  var key = null;
  try { key = localStorage.getItem(KEY_NAME); } catch (e) {}
  if (!key || key.length < 24) {
    var a = new Uint8Array(24); (window.crypto || window.msCrypto).getRandomValues(a);
    key = Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    try { localStorage.setItem(KEY_NAME, key); } catch (e) {}
  }
  var $ = function (id) { return document.getElementById(id); };
  var money = function (v) { return (Math.round(Number(v || 0) * 100) / 100).toFixed(2); };
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
  function view(id) { ['vIntro', 'vLive', 'vPaid', 'vDone', 'vWait', 'vMsg'].forEach(function (v) { if ($(v)) $(v).classList.toggle('on', v === id); }); }
  function toast(t) { var e = $('toast'); e.textContent = t; e.classList.add('on'); clearTimeout(e._t); e._t = setTimeout(function () { e.classList.remove('on'); }, 1700); }

  var prev = {}, timer = null, status = null, paidShown = false, order = null, ringing = null, onLive = false;

  function renderCart(cart) {
    var lines = (cart && cart.lines) || [];
    var now = {}, html = '';
    if (!lines.length) html = '<div class="empty">الكاشير يجهز طلبك…<br>أول ما يضيف شي يطلع هنا</div>';
    lines.forEach(function (l) {
      var k = l.name + '|' + l.unit_price;
      now[k] = l.quantity;
      var cls = prev[k] == null ? ' new' : (prev[k] !== l.quantity ? ' chg' : '');
      html += '<div class="it' + cls + '"><div class="th">' + (l.image_url ? '<img src="' + esc(l.image_url) + '" alt="">' : '🧾') + '</div>'
        + '<div class="n"><b>' + esc(l.name) + '</b><em>' + l.quantity + ' × ' + (l.base_price ? '<s style="opacity:.6">' + money(l.base_price) + '</s> ' : '') + money(l.unit_price) + ' ر.س</em></div><strong>' + money(l.line_total) + '</strong></div>';
    });
    Object.keys(now).forEach(function (k) { if (prev[k] == null && Object.keys(prev).length) toast('انضاف لطلبك: ' + k.split('|')[0]); });
    Object.keys(prev).forEach(function (k) { if (now[k] == null) toast('انشال من طلبك: ' + k.split('|')[0]); });
    prev = now;
    $('lines').innerHTML = html;
    var total = Number(cart && cart.total || 0), vat = Number(cart && cart.vat || 0), disc = Number(cart && cart.discount || 0);
    $('sub').textContent = money(total - vat); $('vat').textContent = money(vat); $('total').textContent = money(total) + ' ر.س';
    $('discRow').style.display = disc > 0 ? 'flex' : 'none'; $('disc').textContent = '−' + money(disc);
  }

  function tab(id) {
    document.querySelectorAll('#tabs button').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-p') === id); });
    ['pPager', 'pReceipt', 'pLoyal', 'pNext'].forEach(function (p) { $(p).classList.toggle('on', p === id); });
  }

  function showPaid(r, finished, first) {
    if (paidShown) return; paidShown = true; order = null;
    $('paidHow').textContent = (r.method || '') + ' · ' + money(r.total) + ' ر.س' + (r.number ? ' · فاتورة ' + r.number : '');
    var tabs = [];
    if (r.order && r.order.no) {
      tabs.push(['pPager', '🔔 البيجر']);
      $('ordNo').textContent = r.order.no; $('armed').textContent = '● التنبيه شغّال';
      $('eta').textContent = r.order.eta ? 'جاهز خلال ~' + r.order.eta + ' دقائق' : 'نجهز طلبك';
      if (r.order.url) {
        var base = r.order.url.replace(/\/?$/, '');
        order = { url: base + '/status', no: r.order.no, token: base.split('/').pop(), item: (r.items || []).length === 1 ? r.items[0].name : null };
      }
    }
    tabs.push(['pReceipt', '🧾 الفاتورة']);
    if (r.loyalty) tabs.push(['pLoyal', '⭐ الولاء']);
    if (r.self_order_url) tabs.push(['pNext', '📱 المرة الجاية']);
    $('tabs').innerHTML = tabs.map(function (t) { return '<button type="button" data-p="' + t[0] + '">' + t[1] + '</button>'; }).join('');
    document.querySelectorAll('#tabs button').forEach(function (b) { b.onclick = function () { tab(b.getAttribute('data-p')); }; });
    $('rc').innerHTML = '<div style="text-align:center;font-weight:900;margin-bottom:8px">فاتورتك</div>'
      + (r.items || []).map(function (i) { return '<div class="r"><span>' + i.quantity + ' × ' + esc(i.name) + '</span><span>' + money(i.line_total) + '</span></div>'; }).join('')
      + '<div class="r t"><span>الإجمالي</span><span>' + money(r.total) + ' ر.س</span></div>'
      + (r.receipt_url ? '<a class="btn" href="' + esc(r.receipt_url) + '">افتح الفاتورة الضريبية (بالباركود)</a>' : '');
    if (r.loyalty) {
      var L = r.loyalty, h = '<b style="font-size:16px">بطاقة ولائك</b>';
      if (L.mode === 'points') h += '<div style="font-size:44px;font-weight:900;margin-top:10px">' + L.points + '</div><div style="opacity:.8">نقطة</div>';
      else {
        var need = Math.max(1, L.stamps_required || 10), have = Math.min(need, L.stamps || 0);
        h += '<div class="stamps">' + Array.from({ length: need }, function (_, i) { return '<i class="' + (i < have ? 'f' : '') + (i === have - 1 ? ' n' : '') + '">' + (i < have ? '☕' : '') + '</i>'; }).join('') + '</div>';
        h += '<div style="margin-top:12px;font-size:13.5px;opacity:.9">' + (L.reward_available ? '🎁 مكافأتك جاهزة في زيارتك الجاية' : 'انضاف لك ختم ✓ باقي ' + Math.max(0, need - have) + ' وتاخذ مكافأتك') + '</div>';
      }
      if (L.card_url) h += '<a class="btn o" href="' + esc(L.card_url) + '">احفظ بطاقتك</a>';
      $('ly').innerHTML = h;
    }
    if (r.self_order_url) $('selfLink').href = r.self_order_url;
    if ($('doneL')) {
      $('doneP').textContent = r.order && r.order.no ? 'انتهى طلبك رقم ' + r.order.no + '.' : 'انتهى طلبك.';
      $('doneL').innerHTML = tabs.filter(function (t) { return t[0] !== 'pPager'; }).map(function (t) { return '<button type="button" data-p="' + t[0] + '">' + t[1] + '</button>'; }).join('');
      document.querySelectorAll('#doneL button').forEach(function (b) { b.onclick = function () { view('vPaid'); tab(b.getAttribute('data-p')); }; });
    }
    tab(tabs[0][0]);
    // The order's life is over: collected at the counter, «استلمت» here, or nothing left to wait for.
    if (ENDS && (order ? finished || ended(order) : first)) { view('vDone'); if (order) { ended(order, true); askReview(order); } return; }
    view('vPaid');
    if (order) follow(order);
  }

  // This phone remembers the orders it finished, so scanning again starts fresh.
  function ended(o, set) { try { var k = 'zad_done_' + o.token; if (set) localStorage.setItem(k, '1'); return localStorage.getItem(k) === '1'; } catch (e) { return false; } }
  function askReview(o) { if (window.ZadReview) ZadReview.show(o); }

  // One order until it is handed over. It keeps ringing even if the customer already started another one.
  async function follow(o) {
    try {
      var j = await (await fetch(o.url, { cache: 'no-store' })).json();
      var s = j.data && j.data.status;
      if (o.over) return;
      o.eta = j.data && j.data.eta_at; o.status = s;
      if (s === 'ready' && !o.hushed && !ringing) { ringing = o; $('ringNo').textContent = o.no; $('ring').classList.add('on'); ZadAlarm.ring(TONE); }
      if (s === 'collected') { finish(o); return; }
    } catch (e) {}
    setTimeout(function () { follow(o); }, zadWait(ENDS, o.eta, o.status === 'preparing'));
  }
  function stopRing(o) { o.hushed = true; if (ringing !== o) return; ringing = null; ZadAlarm.stop(); $('ring').classList.remove('on'); }
  function finish(o) {
    stopRing(o);
    if (!ENDS) { $('armed').textContent = 'تم الاستلام — بالعافية'; askReview(o); o.over = true; return; }
    o.over = true; ended(o, true);
    if (onLive || order !== o) { toast('بالعافية، انتهى طلبك رقم ' + o.no); return; }
    view('vDone'); askReview(o);
  }
  $('got').onclick = function () {
    var o = ringing; if (!o) return;
    if (ENDS) { finish(o); return; }
    stopRing(o); tab('pReceipt'); askReview(o);
  };

  function apply(d, first) {
    status = d.status; onLive = d.status === 'open';
    if (d.status === 'open') { view('vLive'); renderCart(d.cart); return true; }
    if (d.status === 'waiting') { view('vWait'); return true; }
    if (d.status === 'paid') { showPaid(d.result || {}, d.finished, first); return false; }
    if (d.status === 'released') { view('vMsg'); $('msgT').textContent = 'الكاشير انتقل لعميل ثاني'; $('msgP').textContent = 'لو هذا طلبك، اضغط تحت وامسح من جديد.'; return false; }
    if (d.status === 'expired') { view('vMsg'); $('msgT').textContent = 'انتهت هذي الصفحة'; $('msgP').textContent = 'فاتورتك محفوظة في رابطها. للطلب الجديد اضغط تحت.'; return false; }
    view('vIntro'); return false;
  }
  async function poll() {
    clearTimeout(timer);
    try {
      var j = await (await fetch(API + '/state?key=' + key, { cache: 'no-store' })).json();
      if (!apply(j.data || {})) return;
    } catch (e) {}
    timer = setTimeout(poll, document.hidden ? 4000 : (status === 'waiting' ? 3000 : 1200));
  }
  async function join(mine) {
    ZadAlarm.unlock(TONE);
    try {
      var r = await fetch(API + '/join', { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(mine === true ? { key: key, mine: true } : { key: key }) });
      var j = await r.json();
      paidShown = false; prev = {};
      if (apply(j.data || {})) { if (onLive) toast('متصل بـ{{ $stationName }} ✓'); poll(); }
    } catch (e) { toast('تعذر الاتصال، جرّب مرة ثانية'); }
  }
  $('go').onclick = join;
  // «الكاشير انتقل لعميل ثاني»: the first customer takes his own order back.
  $('again').onclick = function () { join(status === 'released'); };
  if ($('mine')) $('mine').onclick = function () { join(true); };
  if ($('next')) { $('next').onclick = join; $('more').onclick = join; }
  // A phone already joined (a refresh): show its order straight away; any tap re-arms the sound.
  document.addEventListener('pointerdown', function () { ZadAlarm.unlock(TONE); }, { once: true });
  document.addEventListener('visibilitychange', function () { if (!document.hidden && (status === 'open' || status === 'waiting')) poll(); });
  (async function () {
    try {
      var j = await (await fetch(API + '/state?key=' + key, { cache: 'no-store' })).json();
      if (apply(j.data || {}, true)) poll();
    } catch (e) {}
  })();
})();
</script>
</body>
</html>
