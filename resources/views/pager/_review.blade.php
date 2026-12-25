{{-- «كيف كان طلبك؟» after collecting. The stars go to the shop's owner; the Google button is there for
     every customer, whatever the stars (Google's rules), and Google opens for him to write by himself. --}}
@if(!empty($review))
<style>
  .rvw{position:fixed;inset:0;z-index:60;background:rgba(11,27,58,.55);display:none;align-items:flex-end;justify-content:center}
  .rvw.on{display:flex}
  .rvw .sheet{background:#fff;color:#14151C;width:100%;max-width:480px;border-radius:26px 26px 0 0;padding:26px 20px calc(env(safe-area-inset-bottom) + 18px);text-align:center;animation:rvw .35s cubic-bezier(.2,.9,.3,1)}
  @keyframes rvw{from{transform:translateY(60%);opacity:0}}
  .rvw h2{font-size:23px;font-weight:900;margin:0 0 4px} .rvw .who{color:#7A8090;font-size:15px;margin:0;line-height:1.7}
  .rvw .q{font-size:18px;font-weight:800;margin:16px 0 0}
  .rvw .stars{display:flex;justify-content:center;gap:4px;margin:8px 0 2px;direction:rtl}
  .rvw .stars button{border:0;background:none;font-size:46px;line-height:1;color:#DADDE5;padding:4px;cursor:pointer;font-family:inherit}
  .rvw .stars button.f{color:#F6A21E}
  .rvw .thx{min-height:22px;color:#1BAA4B;font-size:14px;font-weight:800}
  .rvw .ggl{display:block;background:#1A73E8;color:#fff;text-decoration:none;border-radius:16px;padding:16px;font-size:17px;font-weight:900;margin-top:12px}
  .rvw .fine{color:#7A8090;font-size:12.5px;margin:8px 0 0;line-height:1.7}
  .rvw .x{border:0;background:none;color:#7A8090;font:800 15px inherit;font-family:inherit;padding:12px 20px;margin-top:4px;cursor:pointer}
</style>
<div class="rvw" id="rvw" role="dialog" aria-modal="true" aria-labelledby="rvwT"><div class="sheet">
  <h2 id="rvwT">بالعافية عليك 🧡</h2>
  <p class="who">{{ $review['store'] }}</p>
  <p class="q" id="rvwQ"></p>
  <div class="stars" id="rvwS">@for($i = 1; $i <= 5; $i++)<button type="button" data-s="{{ $i }}" aria-label="{{ $i }} من 5">★</button>@endfor</div>
  <div class="thx" id="rvwX" aria-live="polite"></div>
  <a class="ggl" id="rvwG" href="{{ $review['google'] }}" target="_blank" rel="noopener">قيّمنا في قوقل ماب</a>
  <p class="fine">يفتح لك قوقل، وتكتب تقييمك بحسابك.</p>
  <button class="x" id="rvwC" type="button">إغلاق</button>
</div></div>
<script>
window.ZadReview = (function () {
  var R = @json($review), box = document.getElementById('rvw'), shown = false;
  // This phone remembers the orders it was asked about, so a refresh does not ask again.
  function asked(set) { try { var k = 'zad_rvw_' + R.token; if (set) localStorage.setItem(k, '1'); return localStorage.getItem(k) === '1'; } catch (e) { return false; } }
  var buttons = [].slice.call(document.querySelectorAll('#rvwS button'));
  function paint(n) { buttons.forEach(function (b, i) { b.classList.toggle('f', i < n); }); }
  function send(body) {
    if (!R.token) return Promise.reject();
    return fetch('/api/v1/order-review/' + R.token, { method: 'POST', keepalive: true,
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(body) })
      .then(function (r) { if (!r.ok) throw 0; });
  }
  buttons.forEach(function (b) { b.onclick = function () {
    var n = Number(b.getAttribute('data-s')), x = document.getElementById('rvwX');
    paint(n); x.textContent = '';
    send({ stars: n }).then(function () { R.stars = n; asked(true); x.textContent = 'شكراً لك، وصل تقييمك للمحل ✓'; })
      .catch(function () { paint(R.stars || 0); x.textContent = 'ما وصل التقييم، جرّب مرة ثانية.'; });
  }; });
  document.getElementById('rvwG').addEventListener('click', function () { send({ google: true }).catch(function () {}); });
  document.getElementById('rvwC').onclick = function () { asked(true); box.classList.remove('on'); };
  return {
    // Once for each order, and never again for an order already rated.
    show: function (more) {
      if (more) { R.token = more.token; R.item = more.item; }
      if (shown || R.stars || asked(false)) return; shown = true;
      document.getElementById('rvwQ').textContent = R.item ? 'كيف كان طلبك «' + R.item + '»؟' : 'كيف كان طلبك؟';
      setTimeout(function () { box.classList.add('on'); }, 500);
    },
    reset: function () { shown = false; R.stars = 0; paint(0); document.getElementById('rvwX').textContent = ''; box.classList.remove('on'); }
  };
})();
</script>
@endif
