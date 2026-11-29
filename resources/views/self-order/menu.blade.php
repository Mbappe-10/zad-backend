<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex">
<meta name="theme-color" content="#0B1B3A">
<title>اطلب من {{ $menu['store']['name'] }}</title>
<style>
  *{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
  body{margin:0;background:#F3F4F7;font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;color:#0B1B3A;padding-bottom:120px}
  header{background:#0B1B3A;color:#fff;padding:22px 18px 18px;text-align:center}
  header img{width:64px;height:64px;border-radius:18px;background:#fff;object-fit:cover}
  header h1{font-size:20px;margin:10px 0 4px} header p{margin:0;color:#C9D3E3;font-size:14px}
  .steps{display:flex;gap:6px;justify-content:center;margin-top:12px;font-size:12px;color:#fff}
  .steps span{background:rgba(255,255,255,.12);padding:6px 10px;border-radius:99px}
  nav{position:sticky;top:0;z-index:5;background:#F3F4F7;display:flex;gap:8px;overflow-x:auto;padding:12px 14px}
  nav a{flex:none;background:#fff;border-radius:99px;padding:8px 14px;text-decoration:none;color:#0B1B3A;font-weight:800;font-size:14px;border:1px solid #E3E6EC}
  section{padding:0 14px} h2{font-size:17px;margin:18px 4px 10px}
  .item{display:flex;gap:12px;align-items:center;background:#fff;border-radius:16px;padding:10px;margin-bottom:10px}
  .item img,.ph{width:72px;height:72px;border-radius:12px;object-fit:cover;background:#FFF1E8;flex:none}
  .info{flex:1;min-width:0} .info b{display:block;font-size:15px} .info small{color:#77808F;display:block;margin-top:2px;line-height:1.5;overflow:hidden;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical}
  .price{color:#F6691E;font-weight:900;margin-top:4px}
  .qty{display:flex;align-items:center;gap:8px}
  .qty button{width:36px;height:36px;border-radius:12px;border:0;font-size:20px;font-weight:900;background:#F6691E;color:#fff}
  .qty button.m{background:#EEF0F4;color:#0B1B3A} .qty span{min-width:18px;text-align:center;font-weight:900}
  .bar{position:fixed;inset:auto 0 0 0;background:#fff;box-shadow:0 -10px 30px rgba(11,27,58,.12);padding:14px 16px calc(14px + env(safe-area-inset-bottom));display:none}
  .bar.on{display:block}
  .bar button{width:100%;padding:16px;border:0;border-radius:16px;background:#F6691E;color:#fff;font-size:17px;font-weight:900;display:flex;justify-content:space-between}
  .sheet{position:fixed;inset:0;background:rgba(11,27,58,.55);display:none;align-items:flex-end;z-index:20}
  .sheet.on{display:flex} .card{background:#fff;width:100%;border-radius:22px 22px 0 0;padding:20px 18px calc(20px + env(safe-area-inset-bottom));max-height:88vh;overflow:auto}
  .line{display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px dashed #E3E6EC;font-size:15px}
  .total{display:flex;justify-content:space-between;font-weight:900;font-size:18px;margin:12px 0}
  input,textarea{width:100%;padding:13px;border-radius:12px;border:1px solid #DDE1E7;font-size:16px;margin-top:8px;font-family:inherit}
  .send{width:100%;margin-top:14px;padding:16px;border:0;border-radius:14px;background:#0B1B3A;color:#fff;font-size:17px;font-weight:900}
  .send:disabled{opacity:.6} .err{color:#D32F2F;font-weight:800;margin-top:10px} .hint{color:#77808F;font-size:13px;line-height:1.7}
  .x{float:left;background:#EEF0F4;border:0;border-radius:10px;width:34px;height:34px;font-size:18px}
  .empty{text-align:center;color:#77808F;padding:40px 20px}
</style>
</head>
<body>
<header>
  @if($logo)<img src="{{ $logo }}" alt="">@endif
  <h1>{{ $menu['store']['name'] }}</h1>
  <p>اطلب من جوالك وادفع عند الكاشير</p>
  <div class="steps"><span>١ اختر</span><span>٢ أرسل</span><span>٣ ادفع برقم طلبك</span></div>
</header>
@if(count($menu['categories']) > 1)
<nav>@foreach($menu['categories'] as $i => $c)<a href="#c{{ $i }}">{{ $c['name'] }}</a>@endforeach</nav>
@endif
@forelse($menu['categories'] as $i => $c)
<section id="c{{ $i }}">
  <h2>{{ $c['name'] }}</h2>
  @foreach($c['products'] as $p)
  <div class="item">
    @if($p['image_url'])<img src="{{ $p['image_url'] }}" alt="" loading="lazy">@else<div class="ph"></div>@endif
    <div class="info"><b>{{ $p['name'] }}</b>@if($p['description'])<small>{{ $p['description'] }}</small>@endif
      <div class="price">{{ rtrim(rtrim(number_format($p['price'], 2, '.', ''), '0'), '.') }} ر.س</div></div>
    <div class="qty" data-id="{{ $p['id'] }}" data-name="{{ $p['name'] }}" data-price="{{ $p['price'] }}">
      <button class="m" type="button" aria-label="أنقص">−</button><span>0</span><button type="button" aria-label="أضف">+</button>
    </div>
  </div>
  @endforeach
</section>
@empty
<div class="empty">المنيو فاضي الحين، اطلب من الكاشير مباشرة.</div>
@endforelse

<div class="bar" id="bar"><button type="button" id="review"><span>راجع طلبك</span><span id="barTotal"></span></button></div>

<div class="sheet" id="sheet"><div class="card">
  <button class="x" type="button" id="close" aria-label="إغلاق">×</button>
  <h2 style="margin-top:4px">طلبك</h2>
  <div id="lines"></div>
  <div class="total"><span>الإجمالي</span><span id="sumTotal"></span></div>
  <input id="name" maxlength="60" placeholder="اسمك (اختياري) — ينادونك فيه">
  <input id="phone" inputmode="tel" maxlength="15" placeholder="جوالك (اختياري) — لنقاط الولاء">
  <textarea id="note" maxlength="200" rows="2" placeholder="ملاحظة (اختياري)"></textarea>
  <div class="err" id="err"></div>
  <button class="send" type="button" id="send">أرسل الطلب للكاشير</button>
  <p class="hint">الدفع عند الكاشير. بعد الإرسال يطلع لك رقم طلبك.</p>
</div></div>

<script>
(function(){
  var cart = {}, api = @json(url('/api/v1/self-order/'.$token.'/orders'));
  var fmt = function(n){ return (Math.round(n*100)/100).toString() + ' ر.س'; };
  function total(){ var t=0; Object.keys(cart).forEach(function(k){ t += cart[k].price*cart[k].q; }); return t; }
  function count(){ var c=0; Object.keys(cart).forEach(function(k){ c += cart[k].q; }); return c; }
  function refresh(){
    document.querySelectorAll('.qty').forEach(function(el){ var it=cart[el.dataset.id]; el.querySelector('span').textContent = it ? it.q : 0; });
    var bar=document.getElementById('bar'); bar.classList.toggle('on', count()>0);
    document.getElementById('barTotal').textContent = count()+' • '+fmt(total());
  }
  document.querySelectorAll('.qty').forEach(function(el){
    var id=el.dataset.id, btn=el.querySelectorAll('button');
    btn[1].onclick=function(){ var it=cart[id]||{name:el.dataset.name,price:parseFloat(el.dataset.price),q:0}; if(it.q<20){it.q++;} cart[id]=it; refresh(); };
    btn[0].onclick=function(){ var it=cart[id]; if(!it) return; it.q--; if(it.q<=0) delete cart[id]; refresh(); };
  });
  var sheet=document.getElementById('sheet');
  document.getElementById('review').onclick=function(){
    var html=''; Object.keys(cart).forEach(function(k){ var it=cart[k]; var d=document.createElement('div'); d.textContent=it.q+' × '+it.name; html+='<div class="line"><span>'+d.innerHTML+'</span><span>'+fmt(it.price*it.q)+'</span></div>'; });
    document.getElementById('lines').innerHTML=html; document.getElementById('sumTotal').textContent=fmt(total()); sheet.classList.add('on');
  };
  document.getElementById('close').onclick=function(){ sheet.classList.remove('on'); };
  var send=document.getElementById('send'), err=document.getElementById('err');
  send.onclick=function(){
    if(!count()) return; send.disabled=true; err.textContent='';
    var body={items:Object.keys(cart).map(function(k){return {product_id:parseInt(k,10),quantity:cart[k].q};}),
      customer_name:document.getElementById('name').value||null, customer_phone:document.getElementById('phone').value||null, note:document.getElementById('note').value||null};
    fetch(api,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify(body)})
      .then(function(r){ return r.json().then(function(j){ return {ok:r.ok,status:r.status,j:j}; }); })
      .then(function(res){
        if(res.ok && res.j.data && res.j.data.url){ location.href=res.j.data.url; return; }
        var m=(res.j && (res.j.errors ? Object.values(res.j.errors)[0][0] : res.j.message)) || 'تعذّر الإرسال، حاول مرة ثانية.';
        if(res.status===429) m='محاولات كثيرة، انتظر دقيقة وحاول.'; err.textContent=m; send.disabled=false;
      }).catch(function(){ err.textContent='تأكد من الإنترنت وحاول مرة ثانية.'; send.disabled=false; });
  };
})();
</script>
</body>
</html>
