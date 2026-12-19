<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>انضم لبطاقة الولاء — {{ $store->name_ar }}</title>
<style>
  *{box-sizing:border-box} body{margin:0;background:#F3F4F7;font-family:-apple-system,"SF Arabic","Segoe UI",Tahoma,Arial,sans-serif;color:#0B1B3A}
  .wrap{max-width:420px;margin:0 auto;padding:30px 18px;text-align:center}
  .logo{width:76px;height:76px;border-radius:22px;background:#fff;object-fit:cover}
  h1{font-size:22px;margin:12px 0 4px} p{color:#77808F;line-height:1.7}
  input{width:100%;padding:15px;border-radius:14px;border:1px solid #DDE1E7;font-size:17px;margin-top:10px;text-align:center}
  button{width:100%;margin-top:14px;padding:16px;border:0;border-radius:14px;background:#F6691E;color:#fff;font-size:17px;font-weight:900}
  .err{color:#D32F2F;font-weight:800}
  .box{background:#fff;border-radius:18px;padding:18px;margin-top:16px}
</style>
</head>
<body><div class="wrap">
  @if($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
  <h1>بطاقة ولاء {{ $store->name_ar }}</h1>
  <p>{{ $program['mode'] === 'stamps' ? 'كل '.$program['stamps_required'].' طلبات ولك مكافأة بـ '.number_format($program['stamp_reward_value'], 0).' ر.س' : 'كل ريال يعطيك نقاط تنصرف خصم' }} — مجاناً.</p>
  @if($exists)
    <div class="box"><b>رقمك مسجّل عندنا من قبل 👍</b><p>اطلب من الكاشير يرسل لك بطاقتك على الواتساب.</p></div>
  @else
    <form method="post" class="box">
      @csrf
      @if($error)<div class="err">{{ $error }}</div>@endif
      <input name="phone" inputmode="tel" placeholder="رقم جوالك 05XXXXXXXX" required>
      <input name="name" placeholder="اسمك (اختياري)">
      <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;font-size:14px;line-height:1.6;text-align:right">
        <input type="checkbox" name="consent" value="1" required style="width:20px;height:20px;margin-top:3px">
        <span>أوافق إن {{ $store->name_ar }} يحفظ رقمي لبطاقة الولاء ويرسل لي رسائل طلباتي وعروضه. أقدر ألغي متى ما بغيت.</span>
      </label>
      <button>احصل على بطاقتي</button>
    </form>
  @endif
</div></body>
</html>
