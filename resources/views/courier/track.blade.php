<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">@unless($t['done'])<meta http-equiv="refresh" content="20">@endunless
<title>توصيل {{ $t['store'] }}</title>
<style>
body{margin:0;background:#f3f6fa;color:#12284c;font-family:system-ui,-apple-system,"Segoe UI",Tahoma,sans-serif;display:grid;min-height:100vh;place-items:center;padding:16px;box-sizing:border-box}
main{background:#fff;border-radius:22px;padding:26px 22px;width:100%;max-width:400px;text-align:center;box-sizing:border-box}
h1{font-size:19px;margin:0 0 4px}p{margin:6px 0;color:#5d6b82;line-height:1.7}
.s{font-size:25px;font-weight:800;margin:20px 0 6px}
.c{background:#fff3e9;border-radius:18px;padding:16px;margin:18px 0}
.c b{display:block;font-size:46px;letter-spacing:10px;color:#c94f10;direction:ltr;margin-top:4px}
a{display:block;background:#12284c;color:#fff;text-decoration:none;border-radius:14px;padding:14px;font-weight:700;margin-top:16px}
</style>
</head>
<body><main>
<h1>{{ $t['store'] }}</h1><p>طلبك {{ $t['number'] }}</p>
<div class="s">{{ $t['label'] }}</div>
@if($t['code'])
<div class="c">رمز الاستلام<b>{{ $t['code'] }}</b><p>أعطه للمندوب بعد ما يوصلك طلبك، وليس قبل.</p></div>
@elseif(! $t['done'])
<p>رمز الاستلام يطلع لك هنا لما يتحرك المندوب لك.</p>
@endif
@if($t['driver'])<p>المندوب: {{ $t['driver']['name'] }}</p>@if($t['driver']['phone'])<a href="tel:{{ $t['driver']['phone'] }}">اتصل بالمندوب</a>@endif @endif
</main></body>
</html>
