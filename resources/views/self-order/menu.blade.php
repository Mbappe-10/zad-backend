<!doctype html>
<html lang="{{ $lang ?? 'ar' }}" dir="{{ ($langs[$lang ?? 'ar']['dir'] ?? 'rtl') }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex">
<meta name="theme-color" content="{{ $c['bg'] }}">
<title>اطلب من {{ $menu['store']['name'] }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@500;700;800;900&display=swap" rel="stylesheet">
<style>
  :root{--bg:{{ $c['bg'] }};--ink:{{ $c['ink'] }};--mute:{{ $c['mute'] }};--acc:{{ $c['acc'] }};--acc2:{{ $c['acc2'] }};--on:{{ $c['onAcc'] }};--line:{{ $c['line'] }};--paper:{{ $c['paper'] ?? '#FFFFFF' }};--glow:{{ $c['acc2'] }}55}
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
  .item{position:relative;background:var(--paper);border-radius:20px;overflow:hidden;box-shadow:0 0 0 1px var(--line);transition:transform .35s cubic-bezier(.2,.9,.3,1.2),box-shadow .35s;animation:rise .6s cubic-bezier(.2,.9,.3,1) both}
  @keyframes rise{from{opacity:0;transform:translateY(18px)}}
  .item.in{box-shadow:0 14px 26px -12px var(--glow),0 0 0 2px var(--acc)}
  .ph{position:relative;aspect-ratio:1/1;background:var(--paper);display:grid;place-items:center;overflow:hidden}
  .ph img{width:100%;height:100%;object-fit:contain;display:block;transition:transform .6s cubic-bezier(.2,.9,.3,1)}
  .item:hover .ph img{transform:scale(1.05)}
  .ph .no{width:100%;height:100%;background:var(--line)}
  .band{position:absolute;inset-inline:0;bottom:0;background:color-mix(in srgb,var(--paper) 95%,transparent);padding:8px 12px 9px;display:flex;align-items:baseline;justify-content:space-between;gap:6px;border-top-left-radius:14px;border-top-right-radius:14px;box-shadow:0 -6px 14px -10px #0004}
  .band b{font-size:14px;font-weight:900;line-height:1.3;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;min-width:0}
  .ph em{position:absolute;top:8px;left:8px;min-width:23px;height:23px;border-radius:12px;background:var(--acc);color:var(--on);font-style:normal;font-size:12px;font-weight:900;display:grid;place-items:center;padding:0 5px;transform:scale(0);transition:transform .35s cubic-bezier(.3,1.6,.5,1)}
  .item.in .ph em{transform:scale(1)}
  .price{color:var(--acc);font-weight:900;white-space:nowrap;font-size:13px}
  .ctl{position:absolute;left:8px;bottom:56px;z-index:2}
  .add{height:38px;padding:0 14px;border-radius:14px;background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on);font-weight:900;font-size:14px;box-shadow:0 8px 16px -6px var(--glow);position:relative;overflow:hidden;flex:none}
  .stp{display:flex;align-items:center;gap:4px;background:var(--paper);border-radius:14px;padding:3px;box-shadow:0 0 0 1px var(--line);flex:none}
  .stp button{width:34px;height:34px;border-radius:11px;font-size:20px;font-weight:900;display:grid;place-items:center;position:relative;overflow:hidden;transition:transform .12s}
  .stp button:active,.add:active{transform:scale(.9)}
  .stp .p{background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on)}
  .stp .m{background:transparent;color:var(--ink)}
  .stp span{min-width:20px;text-align:center;font-weight:900}
  .pop{animation:pop .35s cubic-bezier(.3,1.5,.5,1)} @keyframes pop{from{transform:scale(.6);opacity:.3}}
  .roll{display:inline-block;animation:roll .3s cubic-bezier(.2,.9,.3,1.3)} @keyframes roll{from{transform:translateY(-70%);opacity:0}}
  .rip{position:absolute;border-radius:50%;background:#fff8;transform:scale(0);animation:rip .5s ease-out forwards;pointer-events:none} @keyframes rip{to{transform:scale(4);opacity:0}}
  .fly{position:fixed;left:0;top:0;width:58px;height:58px;border-radius:50%;object-fit:cover;z-index:30;pointer-events:none;box-shadow:0 10px 20px #0004}
  .bar{position:fixed;inset-inline:12px;bottom:calc(14px + env(safe-area-inset-bottom));max-width:536px;margin:0 auto;height:62px;border-radius:20px;background:var(--ink);color:var(--bg);display:flex;align-items:center;gap:10px;padding:0 10px 0 16px;transform:translateY(140px);transition:transform .45s cubic-bezier(.2,.9,.3,1.2);z-index:8;box-shadow:0 12px 26px #0005}
  .bar.on{transform:none}
  .bar .cnt{width:36px;height:36px;border-radius:12px;background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on);display:grid;place-items:center;font-weight:900}
  .bar .tt{flex:1;font-weight:900;font-size:17px;line-height:1.1}.bar .tt small{display:block;font-size:11px;opacity:.7;font-weight:700}
  .bar .go{background:var(--bg);color:var(--ink);font-weight:900;font-size:15px;padding:11px 16px;border-radius:14px}
  .bump{animation:bump .35s} @keyframes bump{40%{transform:scale(1.2)}}
  .sheet{position:fixed;inset:0;z-index:20;pointer-events:none}
  .sheet .sc{position:absolute;inset:0;background:#0000;transition:background .3s}
  .sheet .card{position:absolute;inset-inline:0;bottom:0;max-width:560px;margin:0 auto;max-height:90vh;overflow:auto;background:var(--bg);border-radius:26px 26px 0 0;padding:12px 18px calc(18px + env(safe-area-inset-bottom));transform:translateY(105%);transition:transform .42s cubic-bezier(.2,.9,.3,1)}
  .sheet.on{pointer-events:auto}.sheet.on .sc{background:#0007}.sheet.on .card{transform:none}
  .gr{width:42px;height:5px;border-radius:3px;background:#dde1e8;margin:0 auto 12px}
  .card h3{font-size:20px;font-weight:900;margin:0 0 6px}
  .line{display:flex;align-items:center;gap:10px;padding:9px 0;border-bottom:1px solid var(--line)}
  .line img,.line .no{width:46px;height:46px;border-radius:12px;object-fit:cover;background:var(--line)}
  .line .nm{flex:1;font-weight:800;font-size:14.5px;line-height:1.3}.line .nm small{display:block;color:var(--acc);font-weight:900}
  label{display:block;font-size:13px;font-weight:800;color:var(--mute);margin-top:12px}
  input,textarea{width:100%;padding:12px 13px;border-radius:14px;border:1px solid var(--line);background:var(--paper);font:600 16px Tajawal,sans-serif;margin-top:5px;color:var(--ink);resize:none}
  input:focus,textarea:focus{outline:2px solid var(--acc2);outline-offset:0}
  .total{display:flex;justify-content:space-between;font-weight:900;font-size:18px;margin:14px 0 4px}
  .send{width:100%;margin-top:10px;height:54px;border-radius:16px;background:linear-gradient(135deg,var(--acc),var(--acc2));color:var(--on);font-size:17px;font-weight:900}
  .send:disabled{opacity:.6}
  .err{color:#D32F2F;font-weight:800;margin-top:10px;min-height:1px}
  .hint{color:var(--mute);font-size:13px;text-align:center;margin:8px 0 0}
  .empty{text-align:center;color:var(--mute);padding:40px 20px}
  .toast{position:fixed;top:14px;left:50%;translate:-50% -40px;background:var(--ink);color:var(--bg);font-size:13px;font-weight:800;padding:9px 15px;border-radius:13px;opacity:0;transition:.3s;z-index:40;white-space:nowrap;max-width:90vw;overflow:hidden;text-overflow:ellipsis}
  .toast.on{opacity:1;translate:-50% 0}

  /* ---------- the ten looks (classic stays above) ---------- */
  :root{--card:var(--paper)}
  .pvb{position:sticky;top:0;z-index:12;background:var(--acc);color:var(--on);text-align:center;font-weight:900;font-size:13px;padding:7px}
  .tabs{position:sticky;top:0;z-index:5;display:flex;gap:8px;overflow-x:auto;scrollbar-width:none;padding:10px 14px;background:color-mix(in srgb,var(--bg) 90%,transparent);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}
  .tabs::-webkit-scrollbar{display:none}
  .tabs button{flex:none;border:1px solid var(--line);background:transparent;color:var(--ink);border-radius:99px;padding:7px 15px;font-weight:800;font-size:14px}
  .tabs button.on{background:var(--acc);border-color:var(--acc);color:var(--on)}
  .lk{max-width:560px;margin:0 auto;padding-bottom:10px}
  .im{width:100%;height:100%;object-fit:contain;display:block}
  .im0{width:100%;height:100%;display:grid;place-items:center;font-size:34px;font-weight:900;color:var(--acc);background:color-mix(in srgb,var(--acc) 12%,transparent)}
  .pr{font-weight:900;color:var(--acc);white-space:nowrap}
  .q{position:absolute;top:8px;left:8px;min-width:24px;height:24px;border-radius:12px;background:var(--acc);color:var(--on);font-size:12px;font-weight:900;display:none;place-items:center;padding:0 6px;z-index:3}
  .q.on{display:grid}
  /* one add control everywhere: a round + at the card's side, a slim stepper once added */
  .ctl2{flex:none;display:flex;align-items:center}
  .ctl2 .add{width:40px;height:40px;padding:0;border-radius:50%;font-size:0;display:grid;place-items:center;box-shadow:0 6px 14px -6px var(--glow)}
  .ctl2 .add::before{content:"+";font-size:24px;line-height:1;font-weight:900}
  .ctl2 .stp{padding:2px;border-radius:20px;gap:2px}
  .ctl2 .stp button{width:30px;height:30px;border-radius:50%;font-size:18px}
  .rise{animation:rise2 .5s cubic-bezier(.2,.8,.2,1) both}
  @keyframes rise2{from{opacity:0;transform:translateY(14px)}}
  .ctl2 .stp button{width:30px;height:30px;font-size:18px}
  .hintl{color:var(--mute);font-size:12.5px;text-align:center;margin:4px 14px 8px}
  /* magazine */
  .mg-ban{margin:4px 14px 0;height:170px;border-radius:22px;position:relative;overflow:hidden;background:linear-gradient(135deg,var(--acc),var(--ink))}
  .mg-ban img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;opacity:.55;animation:zoom 12s ease-in-out infinite alternate}
  .mg-ban b{position:absolute;bottom:14px;right:16px;font-size:24px;color:#fff;text-shadow:0 2px 10px #0008}
  @keyframes zoom{to{transform:scale(1.15)}}
  .mg-hero{position:relative;margin:12px 14px;border-radius:20px;overflow:hidden;background:var(--card);animation:reveal .6s ease both}
  @keyframes reveal{from{clip-path:inset(0 0 100% 0)}to{clip-path:inset(0)}}
  .mg-hero .ph2{height:220px;padding:12px}
  .row2{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px 12px}
  .row2 .nm{font-weight:900;line-height:1.25}
  .g2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;padding:0 14px}
  .cd{position:relative;background:var(--card);border-radius:18px;overflow:hidden;animation:rise .6s cubic-bezier(.2,.9,.3,1) both}
  .cd .ph2{height:130px;padding:8px}
  .cd .row2{padding:8px 10px}
  .cd .row2 .nm{font-size:14px}
  .cd .row2 .nm .pr{display:block;font-size:13px}
  /* list (carousel, cinematic fallbacks) */
  .ls{display:grid;gap:10px;padding:0 14px}
  .li{position:relative;display:flex;align-items:center;gap:12px;background:var(--card);border-radius:18px;padding:8px}
  .li .ph2{width:74px;height:74px;border-radius:14px;overflow:hidden;flex:none;background:color-mix(in srgb,var(--acc) 8%,transparent)}
  .li .t{flex:1;font-weight:900;line-height:1.25}.li .t small{display:block;font-weight:600;color:var(--mute);font-size:12px}
  /* carousel: an ordered sliding row, one card in focus */
  .cr{display:flex;gap:12px;overflow-x:auto;scroll-snap-type:x mandatory;scrollbar-width:none;padding:6px 14px 14px}
  .cr::-webkit-scrollbar{display:none}
  .cr>div{position:relative;flex:0 0 72%;scroll-snap-align:center;background:var(--card);border-radius:22px;overflow:hidden;transition:transform .45s cubic-bezier(.2,.8,.2,1),opacity .45s}
  .cr>div:not(.on){transform:scale(.92);opacity:.7}
  .cr .ph2{height:190px;padding:12px}
  .dots{display:flex;justify-content:center;gap:6px;margin:-4px 0 10px}
  .dots i{width:7px;height:7px;border-radius:9px;background:var(--line);transition:width .3s}
  .dots i.on{width:20px;background:var(--acc)}
  /* bento: tidy two columns, every fifth card wide */
  .bt{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;padding:0 14px}
  .bt>div{position:relative;background:var(--card);border-radius:18px;overflow:hidden;display:flex;flex-direction:column}
  .bt>div:nth-child(5n+1){grid-column:span 2;flex-direction:row;align-items:center}
  .bt .ph2{height:120px;padding:10px}
  .bt>div:nth-child(5n+1) .ph2{width:46%;height:140px;flex:none}
  .bt .row2{flex:1}
  .bt .nm{font-weight:900;line-height:1.25}
  .bt .nm .pr{display:block;font-size:13px}
  /* circular plates */
  .cp{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:20px 10px;padding:8px 14px;text-align:center}
  .cp .pl{position:relative;width:132px;height:132px;margin:0 auto;border-radius:50%;background:var(--card);padding:14px;animation:inspin .9s ease both}
  .cp .pl::before{content:"";position:absolute;inset:-6px;border-radius:50%;border:2px dashed var(--acc);animation:spin2 14s linear infinite}
  .cp .pl .ph2{width:100%;height:100%;border-radius:50%;overflow:hidden}
  .cp .nm{font-weight:900;margin-top:8px}
  .cp .rw{display:flex;justify-content:center;align-items:center;gap:8px;margin-top:4px;flex-wrap:wrap}
  @keyframes spin2{to{transform:rotate(360deg)}}@keyframes inspin{from{transform:rotate(-120deg) scale(.6);opacity:0}}
  /* cinematic */
  .cn-h{position:relative;height:170px;display:grid;place-items:center;background:radial-gradient(circle,color-mix(in srgb,var(--acc) 35%,#000),#000 72%);border-block:16px solid #000}
  .cn-h .lg{width:78px;height:78px;border-radius:50%;object-fit:cover;background:#fff;animation:pulse 2.4s ease-in-out infinite}
  @keyframes pulse{50%{box-shadow:0 0 0 14px color-mix(in srgb,var(--acc) 30%,transparent)}}
  .cn{display:grid;gap:12px;padding:12px 14px}
  .cn>div{position:relative;height:170px;border-radius:18px;overflow:hidden;background:#111}
  .cn .ph2{position:absolute;inset:0 0 40px;padding:10px;animation:pan 10s ease-in-out infinite alternate}
  @keyframes pan{to{transform:scale(1.12) translateX(-10px)}}
  .cn .ov{position:absolute;inset:auto 0 0 0;padding:10px 12px;background:linear-gradient(transparent,#000d 40%);display:flex;justify-content:space-between;align-items:end;gap:8px;color:#fff}
  .cn .ov .pr{color:var(--acc2)}
  /* heart flip */
  .hf{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;padding:0 14px}
  .hf>div{height:210px;perspective:700px}
  .hf .fl{position:relative;width:100%;height:100%;transform-style:preserve-3d;transition:transform .6s}
  .hf .fl.on{transform:rotateY(180deg)}
  .hf .fa,.hf .ba{position:absolute;inset:0;border-radius:18px;backface-visibility:hidden;-webkit-backface-visibility:hidden;background:var(--card);display:flex;flex-direction:column;padding:10px}
  .hf .fa .ph2{flex:1}.hf .fa b{text-align:center;margin-top:6px}
  .hf .ba{transform:rotateY(180deg);justify-content:center;align-items:center;text-align:center;gap:8px;background:var(--acc);color:var(--on)}
  .hf .ba small{opacity:.85;font-size:12px}
  .hf .ba .pr{color:var(--on)}
  .hf .ba .add,.hf .ba .stp .p{background:var(--on);color:var(--acc)}
  /* vertical story */
  html.story{scroll-snap-type:y mandatory}
  .vs>section{position:relative;min-height:calc(100svh - 70px);scroll-snap-align:start;display:flex;flex-direction:column;justify-content:end;padding:18px 18px 110px}
  .vs .ph2{position:absolute;inset:20px 20px 46%}
  .vs h3{margin:0;font-size:30px;font-weight:900;position:relative}
  .vs small{position:relative;color:var(--mute)}
  .vs .rw{position:relative;display:flex;justify-content:space-between;align-items:center;margin-top:10px}
  .vs-dots{position:fixed;left:10px;top:50%;transform:translateY(-50%);display:grid;gap:6px;z-index:4}
  .vs-dots i{width:6px;height:16px;border-radius:9px;background:color-mix(in srgb,var(--ink) 25%,transparent);transition:height .3s}
  .vs-dots i.on{background:var(--acc);height:28px}
  /* rotating shelf */
  .rs-s{height:220px;perspective:700px;display:grid;place-items:center;overflow:hidden;touch-action:pan-y}
  .rs{width:120px;height:140px;position:relative;transform-style:preserve-3d;transition:transform .7s cubic-bezier(.3,1.4,.5,1)}
  .rs>div{position:absolute;inset:0;border-radius:18px;background:var(--card);padding:10px}
  .rs-sh{height:14px;margin:-18px 50px 0;border-radius:50%;background:radial-gradient(#0005,transparent 70%)}
  .rs-i{margin:12px 14px;padding:16px;border-radius:20px;background:var(--card);text-align:center}
  .rs-i h3{margin:0;font-size:22px}.rs-i small{color:var(--mute)}
  .rs-i .rw{display:flex;justify-content:center;align-items:center;gap:12px;margin-top:10px}
  .nav2{display:flex;justify-content:center;gap:12px;margin-top:4px}
  .nav2 button{border:1px solid var(--acc);background:transparent;color:var(--ink);border-radius:12px;width:52px;height:40px;font-size:20px;font-weight:900}
  /* live mosaic: ordered tiles, one tall tile every six, a soft shine passing */
  .mz{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));grid-auto-rows:150px;gap:10px;padding:0 14px;grid-auto-flow:dense}
  .mz>div{position:relative;border-radius:18px;overflow:hidden;background:var(--card)}
  .mz>div:nth-child(6n+1){grid-row:span 2}
  .mz>div::after{content:"";position:absolute;inset:0;background:linear-gradient(110deg,transparent 40%,#ffffff40 50%,transparent 60%);transform:translateX(-120%);animation:shine 6s ease-in-out infinite;pointer-events:none}
  @keyframes shine{70%,100%{transform:translateX(120%)}}
  .mz .ph2{position:absolute;inset:8px 8px 56px}
  .mz .more{position:absolute;inset:auto 0 0 0;padding:8px 10px;display:flex;justify-content:space-between;align-items:center;gap:6px;background:var(--card)}
  .mz .more .nm{font-weight:900;font-size:13px;line-height:1.2}
  .mz .more .nm .pr{display:block;font-size:12px}
  /* radial dial */
  .rd-t{display:grid;place-items:center;padding-top:6px}
  .rd-t .ring{width:170px;height:170px;border-radius:50%;border:3px solid var(--acc);background:var(--card);padding:16px;overflow:hidden}
  .rd-n{text-align:center;font-weight:900;font-size:20px;margin-top:8px}
  .rd-r{display:flex;justify-content:center;gap:12px;align-items:center;margin:6px 0}
  .rd-w{position:relative;height:230px;overflow:hidden;touch-action:none}
  .rd{position:absolute;left:50%;top:26px;width:380px;height:380px;margin-left:-190px;border-radius:50%;border:1px dashed color-mix(in srgb,var(--acc) 55%,transparent);transition:transform .5s cubic-bezier(.3,1.3,.5,1)}
  .rd>div{position:absolute;left:50%;top:50%;width:70px;height:70px;margin:-35px;border-radius:50%;background:var(--card);overflow:hidden;padding:6px;box-shadow:0 6px 14px #0003}
  .rd-p{position:absolute;left:50%;top:8px;margin-left:-8px;border:8px solid transparent;border-top-color:var(--acc)}
  @media (prefers-reduced-motion:reduce){*{animation-duration:.01s!important;transition-duration:.01s!important}}
  .kc{display:inline-block;font-size:.62em;font-weight:800;opacity:.75;margin-inline-start:4px;white-space:nowrap}
</style>
</head>
<body>
@if($preview)<div class="pvb">معاينة من الكاشير، الطلب ما ينرسل</div>@endif
<header>
  @if($logo)<img src="{{ $logo }}" alt="">@endif
  <h1>{{ $menu['store']['name'] }}</h1>
  <p>{{ $t['tagline'] }}</p>
  <form method="get" style="margin-top:6px">
    @if(request('look'))<input type="hidden" name="look" value="{{ request('look') }}">@endif
    @if(request('theme'))<input type="hidden" name="theme" value="{{ request('theme') }}">@endif
    @if(request('preview'))<input type="hidden" name="preview" value="{{ request('preview') }}">@endif
    <label style="font-size:13px">🌐 {{ $t['lang'] }}
      <select name="lang" onchange="this.form.submit()" style="font:inherit;padding:4px 8px;border-radius:10px;border:1px solid #0002;background:#fff">
        @foreach($langs as $code => $l)<option value="{{ $code }}" @selected($code === $lang)>{{ $l['name'] }}</option>@endforeach
      </select>
    </label>
  </form>
</header>
@if($look === 'classic' && count($menu['categories']) > 1)
<nav id="nav">@foreach($menu['categories'] as $i => $cat)<a href="#c{{ $i }}" data-c="{{ $i }}" class="{{ $i === 0 ? 'on' : '' }}">{{ $cat['name'] }}</a>@endforeach<span class="ind"></span></nav>
@endif
@if($look !== 'classic')
@if(count($menu['categories']) > 1)<div class="tabs" id="tabs"></div>@endif
<div class="lk" id="lk"></div>
@else
<main>
@forelse($menu['categories'] as $i => $cat)
<section id="c{{ $i }}">
  <h2>{{ $cat['name'] }}</h2>
  <div class="grid">
  @foreach($cat['products'] as $k => $p)
  <div class="item" style="animation-delay:{{ min($k, 6) * 60 }}ms" data-id="{{ $p['id'] }}" data-name="{{ $p['name'] }}" data-price="{{ $p['price'] }}" data-img="{{ $p['image_url'] ?? '' }}">
    <div class="ph">@if($p['image_url'])<img src="{{ $p['image_url'] }}" alt="" loading="lazy">@else<div class="no"></div>@endif<em></em></div>
    <div class="ctl"></div>
    <div class="band"><b>{{ $p['name'] }}</b><span class="price">{{ rtrim(rtrim(number_format($p['price'], 2, '.', ''), '0'), '.') }} {{ $t['sar'] }} @if(isset($p['calories']))<small class="kc">{{ $p['calories'] }} {{ $t['kcal'] }}</small>@endif</span></div>
  </div>
  @endforeach
  </div>
</section>
@empty
<div class="empty">{{ $t['empty'] }}</div>
@endforelse
</main>
@endif

<div class="bar" id="bar"><span class="cnt" id="cnt">0</span><span class="tt"><small>{{ $t['total'] }}</small><span id="barTotal"></span></span><button class="go" type="button" id="review">{{ $t['review'] }}</button></div>

<div class="sheet" id="sheet"><div class="sc" id="scrim"></div><div class="card">
  <div class="gr"></div>
  <h3>{{ $t['your_order'] }}</h3>
  <div id="lines"></div>
  <label for="name">{{ $t['name'] }}</label><input id="name" maxlength="60" placeholder="{{ $t['optional'] }}">
  <label for="phone">{{ $t['phone'] }}</label><input id="phone" inputmode="tel" maxlength="15" placeholder="{{ $t['optional'] }}">
  <label style="display:flex;gap:8px;align-items:flex-start;font-size:13px;line-height:1.6;margin-top:6px"><input type="checkbox" id="consent" style="width:18px;height:18px;margin-top:3px;flex:none"><span>{{ $t['consent'] }}</span></label>
  <label for="note">{{ $t['note'] }}</label><textarea id="note" maxlength="200" rows="2" placeholder="{{ $t['optional'] }}"></textarea>
  <div class="total"><span>{{ $t['total'] }}</span><span id="sumTotal"></span></div>
  <div class="err" id="err"></div>
  <button class="send" type="button" id="send">{{ $t['send'] }}</button>
  <p class="hint">{{ $t['hint'] }}</p>
</div></div>
<div class="toast" id="toast"></div>

<script>
(function(){
  var cart = {}, last = null, morph = false, api = @json(url('/api/v1/self-order/'.$token.'/orders'));
  var LOOK = @json($look), PREVIEW = @json($preview), LOGO = @json($logo);
  var T = {!! json_encode($t, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!};
  var CATS = {!! json_encode($cats, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!};
  var P = {}; CATS.forEach(function(c){ c.products.forEach(function(p){ P[p.id] = p; }); });
  var items = Array.prototype.slice.call(document.querySelectorAll('.item'));
  var fmt = function(n){ return (Math.round(n*100)/100).toString() + ' ' + T.sar; };
  function total(){ var t=0; Object.keys(cart).forEach(function(k){ t += cart[k].price*cart[k].q; }); return t; }
  function count(){ var c=0; Object.keys(cart).forEach(function(k){ c += cart[k].q; }); return c; }
  function ctl(id){
    var it = cart[id], pop = (last === id && morph) ? ' pop' : '';
    if (!it) return '<button type="button" class="add'+pop+'" data-a="+" data-id="'+id+'">'+T.add+'</button>';
    return '<div class="stp'+pop+'"><button type="button" class="p" data-a="+" data-id="'+id+'" aria-label="أضف">+</button><span><span class="'+(last===id?'roll':'')+'">'+it.q+'</span></span><button type="button" class="m" data-a="-" data-id="'+id+'" aria-label="أنقص">−</button></div>';
  }
  function refresh(){
    items.forEach(function(el){
      var id = el.dataset.id, it = cart[id];
      el.classList.toggle('in', !!it);
      el.querySelector('.ph em').textContent = it ? it.q : '';
      if (el._q !== (it ? it.q : 0) || el._first === undefined) { el.querySelector('.ctl').innerHTML = ctl(id); el._q = it ? it.q : 0; el._first = 1; }
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-ctl]'), function(box){
      var id = box.dataset.ctl, q = cart[id] ? cart[id].q : 0;
      if (box._q !== q || box._first === undefined) { box.innerHTML = ctl(id); box._q = q; box._first = 1; }
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-qb]'), function(b){
      var q = cart[b.dataset.qb] ? cart[b.dataset.qb].q : 0; b.textContent = q || ''; b.classList.toggle('on', q > 0);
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
    var pd = P[String(id)]; if (!pd) return;
    var el = items.filter(function(x){ return x.dataset.id === String(id); })[0];
    var it = cart[id] || {name:pd.name, price:pd.price, img:pd.img || '', q:0}, was = it.q;
    if (dir === '+') { if (it.q >= 20) return; it.q++; } else { it.q--; }
    last = String(id); morph = (dir === '+' && was === 0) || (dir === '-' && was === 1);
    if (it.q <= 0) delete cart[id]; else cart[id] = it;
    if (dir === '+' && btn && !btn.closest('#lines')) { var card = btn.closest('[data-p]') || el; fly(card && card.querySelector('img')); say(T.added + it.name); }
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
    if (!count()) return;
    if (PREVIEW) { err.textContent = 'هذي معاينة: عند العميل يوصل الطلب للكاشير ويطلع له رقم طلبه.'; return; }
    send.disabled = true; err.textContent = '';
    var body = {items:Object.keys(cart).map(function(k){ return {product_id:parseInt(k,10), quantity:cart[k].q}; }),
      customer_name:document.getElementById('name').value || null, customer_phone:document.getElementById('phone').value || null, phone_consent:document.getElementById('consent').checked, note:document.getElementById('note').value || null};
    fetch(api, {method:'POST', headers:{'Content-Type':'application/json','Accept':'application/json'}, body:JSON.stringify(body)})
      .then(function(r){ return r.json().then(function(j){ return {ok:r.ok, status:r.status, j:j}; }); })
      .then(function(res){
        if (res.ok && res.j.data && res.j.data.url) { location.href = res.j.data.url; return; }
        var m = (res.j && (res.j.errors ? Object.values(res.j.errors)[0][0] : res.j.message)) || 'تعذّر الإرسال، حاول مرة ثانية.';
        if (res.status === 429) m = T.busy; err.textContent = m; send.disabled = false;
      }).catch(function(){ err.textContent = T.offline; send.disabled = false; });
  };

  // ---------- the ten looks ----------
  function esc2(t){ var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
  function img(p){ return p.img ? '<img class="im" src="'+esc2(p.img)+'" alt="" loading="lazy">' : '<div class="im0">'+esc2((p.name||'?').charAt(0))+'</div>'; }
  function ph(p){ return '<div class="ph2">'+img(p)+'</div>'; }
  function pr(p){ return '<span class="pr">'+fmt(p.price)+(p.kcal!=null?' <small class="kc">'+p.kcal+' '+T.kcal+'</small>':'')+'</span>'; }
  function box(p){ return '<div class="ctl2" data-ctl="'+p.id+'"></div>'; }
  function qb(p){ return '<span class="q" data-qb="'+p.id+'"></span>'; }
  var catIx = -1, spin = 0, timers = [];
  function list(){ var a = []; CATS.forEach(function(c, i){ if (catIx < 0 || catIx === i) a = a.concat(c.products); }); return a; }
  var R = {
    magazine: function(L){ var h = L[0];
      return '<div class="mg-ban">'+(h.img?'<img src="'+esc2(h.img)+'" alt="">':'')+'<b>منيو اليوم</b></div>'
        + '<div class="mg-hero" data-p>'+qb(h)+ph(h)+'<div class="row2"><div class="nm">'+esc2(h.name)+'<br>'+pr(h)+'</div>'+box(h)+'</div></div>'
        + '<div class="g2">'+L.slice(1).map(function(p, i){ return '<div class="cd rise" data-p style="animation-delay:'+Math.min(i,8)*60+'ms">'+qb(p)+ph(p)+'<div class="row2"><div class="nm">'+esc2(p.name)+pr(p)+'</div>'+box(p)+'</div></div>'; }).join('')+'</div>'; },
    carousel_3d: function(L){ var m = L.slice(0, 8);
      return '<div class="cr" id="cr">'+m.map(function(p, i){ return '<div data-p class="'+(i?'':'on')+'">'+qb(p)+ph(p)+'<div class="row2"><div class="nm">'+esc2(p.name)+'<br>'+pr(p)+'</div>'+box(p)+'</div></div>'; }).join('')+'</div>'
        + '<div class="dots" id="crd">'+m.map(function(_, i){ return '<i class="'+(i?'':'on')+'"></i>'; }).join('')+'</div><div class="ls">'+L.map(function(p, i){ return li(p, i); }).join('')+'</div>'; },
    bento_tilt: function(L){ return '<div class="bt">'+L.map(function(p, i){ return '<div class="rise" data-p style="animation-delay:'+Math.min(i,8)*60+'ms">'+qb(p)+ph(p)+'<div class="row2"><div class="nm">'+esc2(p.name)+pr(p)+'</div>'+box(p)+'</div></div>'; }).join('')+'</div>'; },
    circular_plates: function(L){ return '<div class="cp">'+L.map(function(p, i){ return '<div class="rise" data-p style="position:relative;animation-delay:'+Math.min(i,8)*60+'ms"><div class="pl" style="animation-delay:'+Math.min(i,8)*70+'ms">'+qb(p)+ph(p)+'</div><div class="nm">'+esc2(p.name)+'</div><div class="rw">'+pr(p)+box(p)+'</div></div>'; }).join('')+'</div>'; },
    cinematic: function(L){ return '<div class="cn-h">'+(LOGO?'<img class="lg" src="'+esc2(LOGO)+'" alt="">':'')+'</div><div class="cn">'+L.map(function(p){ return '<div data-p>'+qb(p)+ph(p)+'<div class="ov"><div><b>'+esc2(p.name)+'</b><br>'+pr(p)+'</div>'+box(p)+'</div></div>'; }).join('')+'</div>'; },
    heart_flip: function(L){ return '<p class="hintl">'+T.flip+'</p><div class="hf">'+L.map(function(p){ return '<div data-p><div class="fl" data-flip>'+'<div class="fa">'+qb(p)+ph(p)+'<b>'+esc2(p.name)+'</b></div><div class="ba"><b>'+esc2(p.name)+'</b>'+(p.desc?'<small>'+esc2(p.desc)+'</small>':'')+pr(p)+box(p)+'</div></div></div>'; }).join('')+'</div>'; },
    vertical_story: function(L){ return '<div class="vs-dots" id="vsd">'+L.map(function(_, i){ return '<i class="'+(i?'':'on')+'"></i>'; }).join('')+'</div><div class="vs">'+L.map(function(p){ return '<section data-p>'+qb(p)+ph(p)+'<h3>'+esc2(p.name)+'</h3>'+(p.desc?'<small>'+esc2(p.desc)+'</small>':'')+'<div class="rw">'+pr(p)+box(p)+'</div></section>'; }).join('')+'</div>'; },
    rotating_shelf: function(L){ var m = L.slice(0, 8), n = m.length, z = Math.round(70 / Math.tan(Math.PI / Math.max(n, 3)));
      return '<div class="rs-s"><div class="rs" id="rs">'+m.map(function(p, i){ return '<div style="transform:rotateY('+(i*360/n)+'deg) translateZ('+z+'px)">'+img(p)+'</div>'; }).join('')+'</div></div><div class="rs-sh"></div><div class="rs-i" id="rsi" data-p></div><div class="nav2"><button type="button" data-rs="-1" aria-label="السابق">›</button><button type="button" data-rs="1" aria-label="التالي">‹</button></div>'
        + (L.length > 8 ? '<div class="ls" style="margin-top:14px">'+L.slice(8).map(function(p, i){ return li(p, i); }).join('')+'</div>' : ''); },
    live_mosaic: function(L){ return '<div class="mz">'+L.map(function(p, i){ return '<div class="rise" data-p style="animation-delay:'+Math.min(i,8)*60+'ms">'+qb(p)+ph(p)+'<div class="more"><div class="nm">'+esc2(p.name)+pr(p)+'</div>'+box(p)+'</div></div>'; }).join('')+'</div>'; },
    radial_dial: function(L){ var n = L.length;
      return '<div class="rd-t" id="rdt" data-p></div><div class="rd-w" id="rdw"><div class="rd-p"></div><div class="rd" id="rd">'+L.map(function(p, i){ var a = i*360/n; return '<div style="transform:rotate('+a+'deg) translateY(-190px) rotate('+(-a)+'deg)">'+img(p)+'</div>'; }).join('')+'</div></div><p class="hintl">دوّر العجلة بإصبعك</p>'; }
  };
  function li(p, i){ return '<div class="li rise" data-p style="animation-delay:'+Math.min(i||0,8)*50+'ms">'+qb(p)+ph(p)+'<div class="t">'+esc2(p.name)+(p.desc?'<small>'+esc2(p.desc)+'</small>':'')+'</div>'+pr(p)+box(p)+'</div>'; }
  function after(L){
    timers.forEach(clearInterval); timers = []; spin = 0;
    var cr = document.getElementById('cr');
    if (cr) { var cards = cr.children, dots = document.querySelectorAll('#crd i'), cur = 0, hold = 0;
      var mark = function(i){ cur = i; Array.prototype.forEach.call(cards, function(c, k){ c.classList.toggle('on', k === i); });
        Array.prototype.forEach.call(dots, function(d, k){ d.classList.toggle('on', k === i); }); };
      var nearest = function(){ var mid = cr.getBoundingClientRect().left + cr.clientWidth / 2, best = 0, bd = 1e9;
        Array.prototype.forEach.call(cards, function(c, k){ var r = c.getBoundingClientRect(), d = Math.abs(r.left + r.width / 2 - mid); if (d < bd) { bd = d; best = k; } }); return best; };
      cr.addEventListener('scroll', function(){ var n = nearest(); if (n !== cur) mark(n); }, {passive:true});
      cr.addEventListener('pointerdown', function(){ hold = Date.now(); });
      timers.push(setInterval(function(){ if (document.hidden || Date.now() - hold < 5000 || cards.length < 2) return;
        var next = cards[(cur + 1) % cards.length]; cr.scrollTo({left: next.offsetLeft - (cr.clientWidth - next.clientWidth) / 2, behavior: 'smooth'}); }, 3500)); }
    var rs = document.getElementById('rs');
    if (rs) { var m = L.slice(0, 8), info = document.getElementById('rsi');
      var show = function(){ var i = ((spin % m.length) + m.length) % m.length, p = m[i]; rs.style.transform = 'rotateY('+(-spin*360/m.length)+'deg)';
        info.innerHTML = '<h3>'+esc2(p.name)+'</h3>'+(p.desc?'<small>'+esc2(p.desc)+'</small>':'')+'<div class="rw">'+pr(p)+box(p)+'</div>'; refresh(); };
      show(); rs.show = show; timers.push(setInterval(function(){ if (!document.hidden) { spin++; show(); } }, 3600)); }
    var rd = document.getElementById('rd');
    if (rd) { var n2 = L.length, step = 360 / n2, top = document.getElementById('rdt'), w = document.getElementById('rdw'), sx = null, base = 0;
      var pick = function(){ var i = ((-Math.round(spin / step)) % n2 + n2) % n2, p = L[i]; rd.style.transform = 'rotate('+spin+'deg)';
        top.innerHTML = '<div class="ring">'+img(p)+'</div><div class="rd-n">'+esc2(p.name)+'</div><div class="rd-r">'+pr(p)+box(p)+'</div>'; refresh(); };
      pick();
      w.onpointerdown = function(e){ sx = e.clientX; base = spin; rd.style.transition = 'none'; w.setPointerCapture(e.pointerId); };
      w.onpointermove = function(e){ if (sx == null) return; spin = base + (e.clientX - sx) * .5; rd.style.transform = 'rotate('+spin+'deg)'; };
      w.onpointerup = function(){ sx = null; rd.style.transition = ''; spin = Math.round(spin / step) * step; pick(); }; }
    if (LOOK === 'vertical_story') { document.documentElement.classList.add('story');
      var secs = document.querySelectorAll('.vs>section'), dots = document.querySelectorAll('#vsd i');
      addEventListener('scroll', function(){ var i = 0; Array.prototype.forEach.call(secs, function(s, k){ if (s.getBoundingClientRect().top < innerHeight / 2) i = k; });
        Array.prototype.forEach.call(dots, function(d, k){ d.classList.toggle('on', k === i); }); }, {passive:true}); }
  }
  function draw(){
    var lk = document.getElementById('lk'); if (!lk) return;
    var L = list();
    if (!L.length) { lk.innerHTML = '<div class="empty">{{ $t['empty'] }}</div>'; return; }
    lk.innerHTML = (R[LOOK] || R.magazine)(L);
    after(L); refresh();
  }
  var tabs = document.getElementById('tabs');
  if (tabs) {
    tabs.innerHTML = '<button type="button" class="on" data-ci="-1">الكل</button>' + CATS.map(function(c, i){ return '<button type="button" data-ci="'+i+'">'+esc2(c.name)+'</button>'; }).join('');
    tabs.addEventListener('click', function(e){ var b = e.target.closest('[data-ci]'); if (!b) return; catIx = parseInt(b.dataset.ci, 10);
      Array.prototype.forEach.call(tabs.children, function(x){ x.classList.toggle('on', x === b); }); draw(); });
  }
  document.addEventListener('click', function(e){
    if (e.target.closest('[data-a]')) return;
    var f = e.target.closest('[data-flip]'); if (f) { f.classList.toggle('on'); return; }
    var r = e.target.closest('[data-rs]'); if (r) { spin += parseInt(r.dataset.rs, 10); var rs = document.getElementById('rs'); if (rs && rs.show) rs.show(); }
  });
  draw();
  refresh();
  document.getElementById('cnt').classList.remove('bump');
})();
</script>
</body>
</html>
