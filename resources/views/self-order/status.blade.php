<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<meta name="theme-color" content="{{ $c['bg'] }}">
<link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@500;700;900&display=swap" rel="stylesheet">
<title>طلبك رقم {{ $o['number'] }} — {{ $store->name_ar }}</title>
<style>
  *{box-sizing:border-box} body{margin:0;background:{{ $c['bg'] }};font-family:Tajawal,-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;color:{{ $c['ink'] }}}
  .wrap{max-width:440px;margin:0 auto;padding:26px 18px;text-align:center}
  .logo{width:60px;height:60px;border-radius:18px;background:#fff;object-fit:cover}
  .num{background:linear-gradient(160deg,{{ $c['ink'] }},color-mix(in srgb,{{ $c['ink'] }} 72%,{{ $c['acc'] }}));color:#fff;border-radius:26px;padding:26px 18px;margin-top:16px}
  .num small{color:#C9D3E3;font-size:15px} .num b{display:block;color:{{ $c['acc2'] }};font-size:84px;line-height:1.1;margin-top:6px}
  .state{margin-top:14px;font-size:20px;font-weight:900} .hint{color:#77808F;line-height:1.8}
  .box{background:#fff;border-radius:18px;padding:16px;margin-top:16px;text-align:start}
  .line{display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px dashed #E3E6EC}
  .total{display:flex;justify-content:space-between;font-weight:900;font-size:18px;margin-top:10px}
  a.btn{display:block;margin-top:16px;padding:15px;border-radius:14px;background:linear-gradient(135deg,{{ $c['acc'] }},{{ $c['acc2'] }});color:{{ $c['onAcc'] }};text-decoration:none;font-weight:900}
  .ok{color:#1B8A4B} .bad{color:#D32F2F}
  .eta{margin-top:6px;font-size:15px;font-weight:700;color:#77808F;min-height:22px}
  .arm{display:block;width:100%;margin-top:14px;padding:14px;border-radius:14px;border:2px dashed {{ $c['acc'] }};background:#fff;color:{{ $c['ink'] }};font:900 15px Tajawal,sans-serif;cursor:pointer}
  .arm.on{border-style:solid;background:#E8F8ED;border-color:#1B8A4B;color:#1B8A4B}
  body.ready{background:#1BAA4B;color:#fff;animation:flash 1s ease 4}
  body.ready .num{background:#fff;color:#1BAA4B} body.ready .num small{color:#1BAA4B} body.ready .num b{color:#1BAA4B}
  body.ready .state{color:#fff;font-size:28px} body.ready .hint{color:#fff;opacity:.9} body.ready .arm,body.ready .eta{display:none}
  body.ready .box{color:{{ $c['ink'] }}}
  @keyframes flash{50%{background:#0E7C33}}
</style>
</head>
<body><div class="wrap">
  @if($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
  <div class="num"><small>رقم طلبك</small><b>{{ $o['number'] }}</b></div>
  <div class="state" id="state"></div>
  <p class="hint" id="hint"></p>
  <div class="eta" id="eta"></div>
  <button class="arm" id="arm" type="button">🔔 فعّل التنبيه: جوالك يرن لما يجهز طلبك</button>
  <p class="hint" style="font-size:13px">خلّ هالصفحة مفتوحة والجوال على الطاولة. لو قفلت الشاشة ما يرن.</p>
  <div class="box">
    @foreach($o['items'] as $i)
      <div class="line"><span>{{ $i['quantity'] }} × {{ $i['name'] }}</span><span>{{ rtrim(rtrim(number_format($i['unit_price'] * $i['quantity'], 2, '.', ''), '0'), '.') }} ر.س</span></div>
    @endforeach
    <div class="total"><span>المطلوب عند الكاشير</span><span>{{ rtrim(rtrim(number_format($o['total'], 2, '.', ''), '0'), '.') }} ر.س</span></div>
  </div>
  <a class="btn" href="{{ $menuUrl }}">طلب جديد</a>
</div>
<script>
(function(){
  var texts={
    waiting:['وصل طلبك للكاشير 👍','توجّه للكاشير وقل له رقم طلبك وادفع.','ok'],
    taken:['الكاشير فتح طلبك','ادفع الحين عند الكاشير.','ok'],
    paid:['تم الدفع، شكراً لك 🎉','بنجهّز طلبك، ويرن جوالك أول ما يجهز.','ok'],
    cancelled:['انلغى الطلب','تواصل مع الكاشير لو تبي تطلب.','bad'],
    expired:['انتهت مهلة الطلب','اطلب من جديد أو من الكاشير مباشرة.','bad']
  };
  var url=@json($statusUrl), status=@json($o['status']), eta=@json($o['eta_at'] ?? null), ready=@json($o['ready'] ?? false);
  var ctx=null, armed=false, rang=false, wake=null;
  function show(s){ var t=texts[s]||texts.waiting; var st=document.getElementById('state'); st.textContent=t[0]; st.className='state '+t[2]; document.getElementById('hint').textContent=t[1]; }
  function tick(){
    var e=document.getElementById('eta');
    if(!eta||ready){ e.textContent=''; return; }
    var s=Math.round((new Date(eta)-new Date())/1000);
    e.textContent=s>0?('⏱ يجهز خلال '+Math.floor(s/60)+':'+String(s%60).padStart(2,'0')):'قرب يجهز…';
  }
  function beep(){
    if(!ctx) return;
    for(var i=0;i<6;i++){ var o=ctx.createOscillator(), g=ctx.createGain(), t=ctx.currentTime+i*0.45;
      o.frequency.value=i%2?1318:988; o.connect(g); g.connect(ctx.destination);
      g.gain.setValueAtTime(0.0001,t); g.gain.exponentialRampToValueAtTime(0.6,t+0.02); g.gain.exponentialRampToValueAtTime(0.0001,t+0.38); o.start(t); o.stop(t+0.4); }
  }
  function ring(){
    document.body.className='ready';
    var st=document.getElementById('state'); st.textContent='🔔 طلبك جاهز! تفضل استلمه'; st.className='state';
    document.getElementById('hint').textContent='توجّه للكاونتر وقل رقم طلبك.';
    if(rang) return; rang=true;
    beep(); setTimeout(beep,3200); setTimeout(beep,6400);
    if(navigator.vibrate) navigator.vibrate([500,200,500,200,900]);
    try{ if(window.Notification&&Notification.permission==='granted') new Notification('طلبك رقم '+@json($o['number'])+' جاهز'); }catch(e){}
    document.title='🔔 طلبك جاهز!';
  }
  // Browsers allow sound only after the visitor touches the page, so any touch arms it
  // and keeps the screen awake.
  async function arm(){
    if(armed) return;
    try{ ctx=ctx||new (window.AudioContext||window.webkitAudioContext)(); await ctx.resume(); var o=ctx.createOscillator(), g=ctx.createGain(); g.gain.value=0.0001; o.connect(g); g.connect(ctx.destination); o.start(); o.stop(ctx.currentTime+0.05); }catch(e){}
    try{ if(window.Notification&&Notification.permission==='default') await Notification.requestPermission(); }catch(e){}
    try{ if('wakeLock' in navigator) wake=await navigator.wakeLock.request('screen'); }catch(e){}
    armed=true; var b=document.getElementById('arm'); b.textContent='✅ التنبيه شغّال، خلّ الصفحة مفتوحة'; b.className='arm on';
  }
  document.addEventListener('pointerdown', arm, {once:true});
  document.getElementById('arm').onclick=arm;
  document.addEventListener('visibilitychange', async function(){
    if(document.visibilityState!=='visible') return;
    if(armed&&'wakeLock' in navigator){ try{ wake=await navigator.wakeLock.request('screen'); }catch(e){} }
    poll();
  });
  function apply(d){
    status=d.status; eta=d.eta_at||null; ready=!!d.ready;
    if(d.collected){ document.body.className=''; show('paid'); document.getElementById('state').textContent='تم الاستلام — بالعافية'; return true; }
    if(ready){ ring(); return false; }
    show(status); return ['cancelled','expired'].indexOf(status)>=0;
  }
  var stop=false;
  function poll(){
    if(stop) return;
    fetch(url,{headers:{Accept:'application/json'},cache:'no-store'}).then(function(r){return r.json();}).then(function(j){
      if(j&&j.data){ stop=apply(j.data); }
    }).catch(function(){});
  }
  if(ready) ring(); else show(status);
  setInterval(tick,1000); tick();
  (function loop(){ poll(); if(!stop) setTimeout(loop, document.hidden?6000:3000); })();
})();
</script>
</body>
</html>
