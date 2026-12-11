<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex">
<meta name="theme-color" content="{{ $c['bg'] }}">
<title>اطلب من {{ $menu['store']['name'] }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@500;700;800;900&display=swap" rel="stylesheet">
<style>
  :root{--bg:{{ $c['bg'] }};--ink:{{ $c['ink'] }};--mute:{{ $c['mute'] }};--acc:{{ $c['acc'] }};--acc2:{{ $c['acc2'] }};--on:{{ $c['onAcc'] }};--line:{{ $c['line'] }};--glow:{{ $c['acc2'] }}55}
  *{box-sizing:border-box;-webkit-tap-highlight-color:transparent;min-width:0}
  body{margin:0;background:var(--bg);color:var(--ink);font-family:Tajawal,-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;padding-bottom:120px;overflow-x:hidden}
  button{font:inherit;border:0;cursor:pointer}
  header{text-align:center;padding:30px 18px 16px;background:radial-gradient(120% 90% at 50% -10%,var(--glow),transparent 70%)}
  header img{width:70px;height:70px;border-radius:50%;object-fit:cover;background:#fff;border:2px solid var(--acc);box-shadow:0 8px 22px var(--glow);animation:float 4s ease-in-out infinite}
  @keyframes float{50%{transform:translateY(-4px)}}
  header h1{font-size:22px;font-weight:900;margin:10px 0 2px}
  header p{margin:0;color:var(--acc);font-weight:800;font-size:14px}
  nav{position:sticky;top:0;z-index:5;display:flex;justify-content:center;gap:22px;overflow-x:auto;scrollbar-width:none;padding:0 16px;border-bottom:1px solid var(--line);background:color-mix(in srgb,var(--bg) 88%,transparent);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}
  nav::-webkit-scrollbar{display:none}
  nav a{flex:none;padding:13px 0;text-decoration:none;color:var(--mute);font-weight:800;font-size:15px;transition:color .25s}
  nav a.on{color:var(--ink)}
  nav .ind{position:absolute;bottom:-1px;height:3px;border-radius:3px;background:linear-gradient(90deg,var(--acc),var(--acc2));transition:left .4s cubic-bezier(.2,.9,.3,1.2),width .4s}
  main{max-width:560px;margin:0 auto}
  h2{font-size:14px;font-weight:900;color:var(--acc);margin:22px 18px 6px;display:flex;align-items:center;gap:8px;scroll-margin-top:60px}
  h2::after{content:"";flex:1;height:1px;background:var(--line)}
  .grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;padding:0 12px}
  .item{position:relative;background:#fff;border-radius:20px;overflow:hidden;box-shadow:0 0 0 1px var(--line);transition:transform .35s cubic-bezier(.2,.9,.3,1.2),box-shadow .35s;animation:rise .6s cubic-bezier(.2,.9,.3,1) both}
  @keyframes rise{from{opacity:0;transform:translateY(18px)}}
  .item.in{box-shadow:0 14px 26px -12px var(--glow),0 0 0 2px var(--acc)}
  .ph{position:relative;aspect-ratio:1/1;background:#fff;display:grid;place-items:center;overflow:hidden}
  .ph img{width:100%;height:100%;object-fit:contain;display:block;transition:transform .6s cubic-bezier(.2,.9,.3,1)}
  .item:hover .ph img{transform:scale(1.05)}
  .ph .no{width:100%;height:100%;background:var(--line)}
  .band{position:absolute;inset-inline:0;bottom:0;background:#fffffff2;padding:8px 12px 9px;display:flex;align-items:baseline;justify-content:space-between;gap:6px;border-top-left-radius:14px;border-top-right-radius:14px;box-shadow:0 -6px 14px -10px #0004}
  .band b{font-size:14px;font-weight:900;line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}
  .ph em{position:absolute;top:8px;left:8px;min-width:23px;height:23px;border-radius:12px;background:var(--acc);color:var(--on);font-style:normal;font-size:12px;font-weight:900;display:grid;place-items:center;padding:0 5px;transform:scale(0);transition:transform .35s cubic-bezier(.3,1.6,.5,1)}
  .item.in .ph em{transform:scale(1)}
  .price{color:var(--acc);font-weight:900;white-space:nowrap;font-size:13px}
  .ctl{position:absolute;left:8px;bottom:56px;z-index:2}
  .add{height:38px;padding:0 14px;border-radius:14px;background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on);font-weight:900;font-size:14px;box-shadow:0 8px 16px -6px var(--glow);position:relative;overflow:hidden;flex:none}
  .stp{display:flex;align-items:center;gap:4px;background:#fff;border-radius:14px;padding:3px;box-shadow:0 0 0 1px var(--line);flex:none}
  .stp button{width:34px;height:34px;border-radius:11px;font-size:20px;font-weight:900;display:grid;place-items:center;position:relative;overflow:hidden;transition:transform .12s}
  .stp button:active,.add:active{transform:scale(.9)}
  .stp .p{background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on)}
  .stp .m{background:transparent;color:var(--ink)}
  .stp span{min-width:20px;text-align:center;font-weight:900}
  .pop{animation:pop .35s cubic-bezier(.3,1.5,.5,1)} @keyframes pop{from{transform:scale(.6);opacity:.3}}
  .roll{display:inline-block;animation:roll .3s cubic-bezier(.2,.9,.3,1.3)} @keyframes roll{from{transform:translateY(-70%);opacity:0}}
  .rip{position:absolute;border-radius:50%;background:#fff8;transform:scale(0);animation:rip .5s ease-out forwards;pointer-events:none} @keyframes rip{to{transform:scale(4);opacity:0}}
  .fly{position:fixed;left:0;top:0;width:58px;height:58px;border-radius:50%;object-fit:cover;z-index:30;pointer-events:none;box-shadow:0 10px 20px #0004}
  .bar{position:fixed;inset-inline:12px;bottom:calc(14px + env(safe-area-inset-bottom));max-width:536px;margin:0 auto;height:62px;border-radius:20px;background:var(--ink);color:#fff;display:flex;align-items:center;gap:10px;padding:0 10px 0 16px;transform:translateY(140px);transition:transform .45s cubic-bezier(.2,.9,.3,1.2);z-index:8;box-shadow:0 12px 26px #0005}
  .bar.on{transform:none}
  .bar .cnt{width:36px;height:36px;border-radius:12px;background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on);display:grid;place-items:center;font-weight:900}
  .bar .tt{flex:1;font-weight:900;font-size:17px;line-height:1.1}.bar .tt small{display:block;font-size:11px;opacity:.7;font-weight:700}
  .bar .go{background:#fff;color:var(--ink);font-weight:900;font-size:15px;padding:11px 16px;border-radius:14px}
  .bump{animation:bump .35s} @keyframes bump{40%{transform:scale(1.2)}}
  .sheet{position:fixed;inset:0;z-index:20;pointer-events:none}
  .sheet .sc{position:absolute;inset:0;background:#0000;transition:background .3s}
  .sheet .card{position:absolute;inset-inline:0;bottom:0;max-width:560px;margin:0 auto;max-height:90vh;overflow:auto;background:#fff;border-radius:26px 26px 0 0;padding:12px 18px calc(18px + env(safe-area-inset-bottom));transform:translateY(105%);transition:transform .42s cubic-bezier(.2,.9,.3,1)}
  .sheet.on{pointer-events:auto}.sheet.on .sc{background:#0007}.sheet.on .card{transform:none}
  .gr{width:42px;height:5px;border-radius:3px;background:#dde1e8;margin:0 auto 12px}
  .card h3{font-size:20px;font-weight:900;margin:0 0 6px}
  .line{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid #f0f1f4}
  .line img,.line .no{width:46px;height:46px;border-radius:12px;object-fit:cover;background:var(--line)}
  .line .nm{flex:1;font-weight:800;font-size:14.5px;line-height:1.3}.line .nm small{display:block;color:var(--acc);font-weight:900}
  label{display:block;font-size:13px;font-weight:800;color:var(--mute);margin-top:12px}
  input,textarea{width:100%;padding:12px 13px;border-radius:14px;border:1px solid var(--line);background:#fafafa;font:600 16px Tajawal,sans-serif;margin-top:5px;color:var(--ink);resize:none}
  input:focus,textarea:focus{outline:2px solid var(--acc2);outline-offset:0}
  .total{display:flex;justify-content:space-between;font-weight:900;font-size:18px;margin:14px 0 4px}
  .send{width:100%;margin-top:10px;height:54px;border-radius:16px;background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on);font-size:17px;font-weight:900}
  .send:disabled{opacity:.6}
  .err{color:#D32F2F;font-weight:800;margin-top:10px;min-height:1px}
  .hint{color:var(--mute);font-size:13px;text-align:center;margin:8px 0 0}
  .empty{text-align:center;color:var(--mute);padding:40px 20px}
  .toast{position:fixed;top:14px;left:50%;translate:-50% -40px;background:var(--ink);color:#fff;font-size:13px;font-weight:800;padding:9px 15px;border-radius:13px;opacity:0;transition:.3s;z-index:40;white-space:nowrap;max-width:90vw;overflow:hidden;text-overflow:ellipsis}
  .toast.on{opacity:1;translate:-50% 0}
  @media (prefers-reduced-motion:reduce){*{animation-duration:.01s!important;transition-duration:.01s!important}}
</style>
</head>
<body>
<header>
  @if($logo)<img src="{{ $logo }}" alt="">@endif
  <h1>{{ $menu['store']['name'] }}</h1>
  <p>اطلب بنفسك · ادفع عند الكاشير</p>
</header>
@if(count($menu['categories']) > 1)
<nav id="nav">@foreach($menu['categories'] as $i => $cat)<a href="#c{{ $i }}" data-c="{{ $i }}" class="{{ $i === 0 ? 'on' : '' }}">{{ $cat['name'] }}</a>@endforeach<span class="ind"></span></nav>
@endif
<main>
@forelse($menu['categories'] as $i => $cat)
<section id="c{{ $i }}">
  <h2>{{ $cat['name'] }}</h2>
  <div class="grid">
  @foreach($cat['products'] as $k => $p)
  <div class="item" style="animation-delay:{{ min($k, 6) * 60 }}ms" data-id="{{ $p['id'] }}" data-name="{{ $p['name'] }}" data-price="{{ $p['price'] }}" data-img="{{ $p['image_url'] ?? '' }}">
    <div class="ph">@if($p['image_url'])<img src="{{ $p['image_url'] }}" alt="" loading="lazy">@else<div class="no"></div>@endif<em></em></div>
    <div class="ctl"></div>
    <div class="band"><b>{{ $p['name'] }}</b><span class="price">{{ rtrim(rtrim(number_format($p['price'], 2, '.', ''), '0'), '.') }} ر.س</span></div>
  </div>
  @endforeach
  </div>
</section>
@empty
<div class="empty">المنيو فاضي الحين، اطلب من الكاشير مباشرة.</div>
@endforelse
</main>

<div class="bar" id="bar"><span class="cnt" id="cnt">0</span><span class="tt"><small>المجموع</small><span id="barTotal"></span></span><button class="go" type="button" id="review">راجع وأرسل</button></div>

<div class="sheet" id="sheet"><div class="sc" id="scrim"></div><div class="card">
  <div class="gr"></div>
  <h3>طلبك</h3>
  <div id="lines"></div>
  <label for="name">اسمك (عشان ننادي عليك)</label><input id="name" maxlength="60" placeholder="اختياري">
  <label for="phone">جوالك (لنقاط الولاء)</label><input id="phone" inputmode="tel" maxlength="15" placeholder="اختياري">
  <label for="note">ملاحظة على الطلب</label><textarea id="note" maxlength="200" rows="2" placeholder="اختياري"></textarea>
  <div class="total"><span>المجموع</span><span id="sumTotal"></span></div>
  <div class="err" id="err"></div>
  <button class="send" type="button" id="send">أرسل الطلب للكاشير</button>
  <p class="hint">الدفع عند الكاشير. بعد الإرسال يطلع لك رقم طلبك.</p>
</div></div>
<div class="toast" id="toast"></div>

<script>
(function(){
  var cart = {}, last = null, morph = false, api = @json(url('/api/v1/self-order/'.$token.'/orders'));
  var items = Array.prototype.slice.call(document.querySelectorAll('.item'));
  var fmt = function(n){ return (Math.round(n*100)/100).toString() + ' ر.س'; };
  function total(){ var t=0; Object.keys(cart).forEach(function(k){ t += cart[k].price*cart[k].q; }); return t; }
  function count(){ var c=0; Object.keys(cart).forEach(function(k){ c += cart[k].q; }); return c; }
  function ctl(id){
    var it = cart[id], pop = (last === id && morph) ? ' pop' : '';
    if (!it) return '<button type="button" class="add'+pop+'" data-a="+" data-id="'+id+'">أضف +</button>';
    return '<div class="stp'+pop+'"><button type="button" class="p" data-a="+" data-id="'+id+'" aria-label="أضف">+</button><span><span class="'+(last===id?'roll':'')+'">'+it.q+'</span></span><button type="button" class="m" data-a="-" data-id="'+id+'" aria-label="أنقص">−</button></div>';
  }
  function refresh(){
    items.forEach(function(el){
      var id = el.dataset.id, it = cart[id];
      el.classList.toggle('in', !!it);
      el.querySelector('.ph em').textContent = it ? it.q : '';
      if (el._q !== (it ? it.q : 0) || el._first === undefined) { el.querySelector('.ctl').innerHTML = ctl(id); el._q = it ? it.q : 0; el._first = 1; }
    });
    var n = count(), c = document.getElementById('cnt');
    document.getElementById('bar').classList.toggle('on', n > 0);
    c.textContent = n; c.classList.remove('bump'); void c.offsetWidth; c.classList.add('bump');
    document.getElementById('barTotal').textContent = fmt(total());
    morph = false;
  }
  var toast = document.getElementById('toast'), tt;
  function say(t){ toast.textContent = t; toast.classList.add('on'); clearTimeout(tt); tt = setTimeout(function(){ toast.classList.remove('on'); }, 1300); }
  function fly(img){
    if (!img || !img.src) return;
    var a = img.getBoundingClientRect(), b = document.getElementById('cnt').getBoundingClientRect();
    if (!b.width) b = {left: innerWidth - 60, top: innerHeight - 60};
    var f = document.createElement('img'); f.src = img.src; f.className = 'fly'; document.body.appendChild(f);
    if (!f.animate) { f.remove(); return; }
    f.animate([
      {transform:'translate('+a.left+'px,'+a.top+'px) scale(1)'},
      {transform:'translate('+((a.left+b.left)/2)+'px,'+(Math.min(a.top,b.top)-80)+'px) scale(.8)', offset:.5},
      {transform:'translate('+b.left+'px,'+b.top+'px) scale(.25)', opacity:.6}
    ], {duration:650, easing:'cubic-bezier(.5,0,.3,1)'}).onfinish = function(){ f.remove(); };
  }
  function change(id, dir, btn){
    var el = items.filter(function(x){ return x.dataset.id === String(id); })[0]; if (!el) return;
    var it = cart[id] || {name:el.dataset.name, price:parseFloat(el.dataset.price), img:el.dataset.img, q:0}, was = it.q;
    if (dir === '+') { if (it.q >= 20) return; it.q++; } else { it.q--; }
    last = String(id); morph = (dir === '+' && was === 0) || (dir === '-' && was === 1);
    if (it.q <= 0) delete cart[id]; else cart[id] = it;
    if (dir === '+' && btn && btn.closest('.item')) { fly(el.querySelector('.ph img')); say('انضاف ' + it.name); }
    refresh();
  }
  document.addEventListener('click', function(e){
    var b = e.target.closest('[data-a]'); if (!b) return;
    var r = b.getBoundingClientRect(), sp = document.createElement('span'); sp.className = 'rip';
    sp.style.cssText = 'width:'+r.width+'px;height:'+r.width+'px;left:'+(e.clientX-r.left-r.width/2)+'px;top:'+(e.clientY-r.top-r.width/2)+'px';
    b.appendChild(sp);
    change(b.dataset.id, b.dataset.a, b);
    if (b.closest('#lines')) { if (!count()) closeSheet(); else openSheet(); }
  });
  // sliding category indicator that follows the scroll
  var nav = document.getElementById('nav');
  if (nav) {
    var links = Array.prototype.slice.call(nav.querySelectorAll('a')), ind = nav.querySelector('.ind'), lock = 0;
    var setOn = function(a){ links.forEach(function(x){ x.classList.toggle('on', x === a); }); ind.style.left = a.offsetLeft + 'px'; ind.style.width = a.offsetWidth + 'px'; };
    setOn(links[0]);
    links.forEach(function(a){ a.addEventListener('click', function(){ lock = Date.now(); setOn(a); }); });
    addEventListener('resize', function(){ setOn(nav.querySelector('a.on') || links[0]); });
    addEventListener('scroll', function(){
      if (Date.now() - lock < 800) return;
      var cur = links[0];
      links.forEach(function(a){ var s = document.getElementById('c' + a.dataset.c); if (s && s.getBoundingClientRect().top < 90) cur = a; });
      if (!cur.classList.contains('on')) setOn(cur);
    }, {passive:true});
  }
  var sheet = document.getElementById('sheet');
  function esc(t){ var d = document.createElement('div'); d.textContent = t; return d.innerHTML; }
  function openSheet(){
    var html = '';
    Object.keys(cart).forEach(function(k){ var it = cart[k];
      html += '<div class="line">' + (it.img ? '<img src="'+esc(it.img)+'" alt="">' : '<div class="no"></div>') + '<div class="nm">'+esc(it.name)+'<small>'+fmt(it.price*it.q)+'</small></div>' + ctl(k) + '</div>'; });
    document.getElementById('lines').innerHTML = html; document.getElementById('sumTotal').textContent = fmt(total()); sheet.classList.add('on');
  }
  function closeSheet(){ sheet.classList.remove('on'); }
  document.getElementById('review').onclick = openSheet;
  document.getElementById('scrim').onclick = closeSheet;
  var send = document.getElementById('send'), err = document.getElementById('err');
  send.onclick = function(){
    if (!count()) return; send.disabled = true; err.textContent = '';
    var body = {items:Object.keys(cart).map(function(k){ return {product_id:parseInt(k,10), quantity:cart[k].q}; }),
      customer_name:document.getElementById('name').value || null, customer_phone:document.getElementById('phone').value || null, note:document.getElementById('note').value || null};
    fetch(api, {method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json'}, body:JSON.stringify(body)})
      .then(function(r){ return r.json().then(function(j){ return {ok:r.ok, status:r.status, j:j}; }); })
      .then(function(res){
        if (res.ok && res.j.data && res.j.data.url) { location.href = res.j.data.url; return; }
        var m = (res.j && (res.j.errors ? Object.values(res.j.errors)[0][0] : res.j.message)) || 'تعذّر الإرسال، حاول مرة ثانية.';
        if (res.status === 429) m = 'محاولات كثيرة، انتظر دقيقة وحاول.'; err.textContent = m; send.disabled = false;
      }).catch(function(){ err.textContent = 'تأكد من الإنترنت وحاول مرة ثانية.'; send.disabled = false; });
  };
  refresh();
  document.getElementById('cnt').classList.remove('bump');
})();
</script>
</body>
</html>
