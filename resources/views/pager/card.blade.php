@php
  $p = $c['program']; $m = $c['member']; $stamps = $p['mode'] === 'stamps';
  $req = max(1, (int) $p['stamps_required']); $filled = min($m['stamps'], $req);
@endphp
<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex"><meta name="theme-color" content="{{ $c['color'] }}">
<meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="{{ $c['store']['name'] }}">
<title>بطاقة الولاء — {{ $c['store']['name'] }}</title>
<style>
  *{box-sizing:border-box} body{margin:0;background:#F3F4F7;font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;color:#0B1B3A}
  .wrap{max-width:420px;margin:0 auto;padding:22px 16px 40px}
  .card{background:{{ $c['color'] }};color:#fff;border-radius:26px;padding:20px;box-shadow:0 20px 40px rgba(0,0,0,.18);position:relative;overflow:hidden}
  .card::after{content:"";position:absolute;left:-60px;bottom:-80px;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.08)}
  .top{display:flex;align-items:center;gap:12px}
  .logo{width:52px;height:52px;border-radius:16px;background:#fff;object-fit:cover}
  .name{font-weight:900;font-size:19px;flex:1}
  .count{font-size:13px;opacity:.85;text-align:left}
  .count b{display:block;font-size:22px}
  .stamps{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin:22px 0 10px}
  .s{aspect-ratio:1;border-radius:50%;border:2px dashed rgba(255,255,255,.55);display:grid;place-items:center;font-size:20px}
  .s.on{background:#fff;border:0;color:{{ $c['color'] }};font-weight:900}
  .pts{font-size:56px;font-weight:900;margin:18px 0 0}
  .meta{display:flex;justify-content:space-between;font-size:13px;opacity:.9;margin-top:8px}
  .qr{background:#fff;border-radius:22px;margin-top:16px;padding:18px;text-align:center}
  .qr svg{width:190px;height:190px}
  .muted{color:#77808F;font-size:13px;line-height:1.7}
  .zad{text-align:center;margin-top:18px;font-size:12px;color:#9AA2AE}
</style>
</head>
<body><div class="wrap">
  <div class="card">
    <div class="top">
      @if($c['store']['logo'])<img class="logo" src="{{ $c['store']['logo'] }}" alt="">@endif
      <div class="name">{{ $c['store']['name'] }}</div>
      <div class="count">{{ $stamps ? 'أختامك' : 'نقاطك' }}<b>{{ $stamps ? $m['stamps'].' / '.$req : $m['points'] }}</b></div>
    </div>
    @if($stamps)
      <div class="stamps">@for($i = 1; $i <= $req; $i++)<div class="s {{ $i <= $filled ? 'on' : '' }}">{{ $i <= $filled ? '✓' : ($i === $req ? '🎁' : '') }}</div>@endfor</div>
      <div class="meta"><span>{{ $filled >= $req ? '🎉 مكافأتك جاهزة!' : 'باقي '.($req - $filled).' وتاخذ مكافأتك' }}</span><span>{{ $m['phone'] }}</span></div>
    @else
      <div class="pts">{{ $m['points'] }} <span style="font-size:20px">نقطة</span></div>
      <div class="meta"><span>تساوي {{ number_format($m['points'] * $p['point_value'], 2) }} ر.س</span><span>{{ $m['phone'] }}</span></div>
    @endif
  </div>
  <div class="qr">
    {!! $qrSvg !!}
    <div class="muted">ورّ هالكود للكاشير مع كل طلب، والأختام تنضاف لحالها.</div>
  </div>
  <p class="muted" style="text-align:center">احفظ البطاقة: من المتصفح اختر «إضافة إلى الشاشة الرئيسية» وتصير عندك زي التطبيق.</p>
  <div class="zad">بطاقة ولاء مجانية من زاد سينك</div>
</div></body>
</html>
