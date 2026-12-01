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
</style>
</head>
<body><div class="wrap">
  @if($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
  <div class="num"><small>رقم طلبك</small><b>{{ $o['number'] }}</b></div>
  <div class="state" id="state"></div>
  <p class="hint" id="hint"></p>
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
    paid:['تم الدفع، شكراً لك 🎉','بنجهّز طلبك. لو عطاك الكاشير رابط متابعة، تقدر تتابع منه.','ok'],
    cancelled:['انلغى الطلب','تواصل مع الكاشير لو تبي تطلب.','bad'],
    expired:['انتهت مهلة الطلب','اطلب من جديد أو من الكاشير مباشرة.','bad']
  };
  var url=@json($statusUrl), status=@json($o['status']);
  function show(s){ var t=texts[s]||texts.waiting; var st=document.getElementById('state'); st.textContent=t[0]; st.className='state '+t[2]; document.getElementById('hint').textContent=t[1]; }
  show(status);
  var timer=setInterval(function(){
    fetch(url,{headers:{Accept:'application/json'}}).then(function(r){return r.json();}).then(function(j){
      if(j&&j.data){ show(j.data.status); if(['paid','cancelled','expired'].indexOf(j.data.status)>=0) clearInterval(timer); }
    }).catch(function(){});
  },5000);
})();
</script>
</body>
</html>
