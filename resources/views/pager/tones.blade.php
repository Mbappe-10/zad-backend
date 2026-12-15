<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex"><meta name="theme-color" content="#0B1B3A">
<title>رنات البيجر — زاد سينك</title>
<style>
  *{box-sizing:border-box} html,body{margin:0}
  body{font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;background:#0B1B3A;color:#fff;padding:18px 16px 28px}
  h1{font-size:19px;margin:4px 0 4px} p{margin:0 0 14px;font-size:13px;opacity:.7;line-height:1.7}
  .t{display:flex;align-items:center;gap:12px;background:rgba(255,255,255,.08);border:2px solid transparent;border-radius:16px;padding:12px 14px;margin-bottom:10px}
  .t.sel{border-color:#F6691E;background:rgba(246,105,30,.14)}
  .t b{flex:1;font-size:16px}
  .t small{display:block;font-size:12px;opacity:.6;font-weight:600;margin-top:2px}
  button{border:0;border-radius:12px;padding:11px 16px;font-size:15px;font-weight:900;background:#F6691E;color:#fff;cursor:pointer;min-width:96px}
  button.on{background:#fff;color:#F6691E}
  .vib{width:100%;margin-top:6px;background:rgba(255,255,255,.12)}
  .note{margin-top:12px;font-size:12px;opacity:.6;line-height:1.7}
</style>
</head>
<body>
  <h1>🔔 رنات البيجر</h1>
  <p>اضغط «اسمع» وارفع صوت جهازك. الرنة تتكرر عند العميل مع اهتزاز لين يضغط «استلمت».</p>
  @foreach($tones as $key => $label)
    <div class="t{{ $selected === $key ? ' sel' : '' }}" id="row-{{ $key }}">
      <b>{{ $label }}@if($selected === $key)<small>المختارة الحين</small>@endif</b>
      <button type="button" data-tone="{{ $key }}">▶ اسمع</button>
    </div>
  @endforeach
  <button type="button" class="vib" id="vib">📳 جرّب الاهتزاز</button>
  <div class="note">الاهتزاز يشتغل على جوالات أندرويد. الآيفون ما يسمح لصفحات الويب بالاهتزاز، فتومض الشاشة بدلها، ويطلع الصوت إذا الجوال مو على الصامت.</div>
@include('pager._alarm')
<script>
(function () {
  var playing = null;
  document.querySelectorAll('button[data-tone]').forEach(function (b) {
    b.onclick = function () {
      var key0 = b.getAttribute('data-tone');
      ZadAlarm.unlock(key0);
      document.querySelectorAll('button[data-tone]').forEach(function (x) { x.className = ''; x.textContent = '▶ اسمع'; });
      var key = b.getAttribute('data-tone');
      if (playing === key) { ZadAlarm.stop(); playing = null; return; }
      playing = key; b.className = 'on'; b.textContent = '■ وقّف';
      ZadAlarm.ring(key, .25);
      setTimeout(function () { if (playing === key) { playing = null; b.className = ''; b.textContent = '▶ اسمع'; } }, 15000);
    };
  });
  document.getElementById('vib').onclick = function () { ZadAlarm.vibrate(); };
})();
</script>
</body>
</html>
