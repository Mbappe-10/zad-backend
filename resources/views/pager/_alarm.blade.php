{{-- The pager alarm, shared by the pager page, the self-order status page and the tone preview.
     Loud on purpose: every tone goes through a compressor so it plays near full volume, and it
     repeats with vibration (Android) until the customer taps "استلمت" or three minutes pass. --}}
<script>
// How long until the page asks again (ms). While the order cooks every 5 s is enough; around its time, every 2 s.
// So a crowd on one shop Wi-Fi does not slow the ring down.
window.zadWait = function (gentle, eta, waiting) {
  if (document.hidden) return 5000;
  if (!gentle) return 1500;
  var left = eta ? new Date(eta) - new Date() : NaN;
  return waiting && left < 60000 && left > -180000 ? 2000 : 5000;
};
window.ZadAlarm = (function () {
  // Each note: [start (s), frequency (Hz), length (s), wave, end frequency for a sweep]
  function seq(list) { return list; }
  var TONES = {
    classic: { cycle: 1.6, notes: seq([0, .25, .5, .75, 1, 1.25].map(function (t, i) { return [t, i % 2 ? 1318 : 988, .2, 'square']; })) },
    loud_alarm: { cycle: 1.5, notes: seq([0, .14, .28, .42, .75, .89, 1.03, 1.17].map(function (t) { return [t, 2300, .09, 'square']; })) },
    dingdong: { cycle: 2.2, notes: [[0, 1047, .75, 'triangle'], [0, 2094, .5, 'sine'], [.7, 784, 1.1, 'triangle'], [.7, 1568, .7, 'sine']] },
    counter_bell: { cycle: 2.0, notes: [[0, 1568, 1.1, 'sine'], [0, 4327, .5, 'sine'], [0, 8467, .25, 'sine'], [.45, 1568, 1.2, 'sine'], [.45, 4327, .5, 'sine'], [.45, 8467, .25, 'sine']] },
    chime: { cycle: 1.8, notes: [[0, 1047, .2, 'triangle'], [.18, 1319, .2, 'triangle'], [.36, 1568, .2, 'triangle'], [.54, 2093, .55, 'triangle'], [.54, 1047, .55, 'square']] },
    siren: { cycle: 1.6, notes: [[0, 650, .7, 'sawtooth', 1500], [.75, 1500, .7, 'sawtooth', 650]] },
    digital: { cycle: 1.3, notes: seq([0, .12, .24, .36].map(function (t) { return [t, 3000, .07, 'square']; })) },
    // A real bell: a hammer hitting fast (every 45 ms) for a second, twice, with metallic partials.
    loud_bell: { cycle: 2.4, notes: (function () {
      var n = [];
      [0, 1.25].forEach(function (start) {
        for (var i = 0; i < 22; i++) {
          var t = start + i * .045;
          n.push([t, 1420, .04, 'square'], [t, 2840, .04, 'triangle'], [t, 3920, .035, 'sine']);
        }
      });
      return n;
    })() },
    soft: { cycle: 2.2, notes: [[0, 660, .45, 'sine'], [.4, 880, .45, 'sine'], [.8, 990, .8, 'sine'], [.8, 1980, .5, 'triangle']] }
  };
  var VIBRATE = [700, 150, 700, 150, 1000];
  var ctx = null, out = null, timer = null, until = 0;

  // The tone rendered to a WAV track (one ring + a pause). iPhone plays a media track that was
  // started once inside a tap much more reliably than a Web Audio context, which it suspends.
  var audio = null, audioKey = null;
  function render(key) {
    var tone = TONES[key] || TONES.classic, rate = 22050, len = Math.ceil((tone.cycle + .9) * rate);
    var mix = new Float32Array(len);
    tone.notes.forEach(function (n) {
      var start = Math.floor(n[0] * rate), count = Math.floor(n[2] * rate), phase = 0;
      var peak = n[3] === 'square' || n[3] === 'sawtooth' ? .55 : .95;
      for (var i = 0; i < count && start + i < len; i++) {
        var t = i / rate, f = n[4] ? n[1] + (n[4] - n[1]) * (i / count) : n[1];
        phase += f / rate; var x = phase % 1, v;
        if (n[3] === 'square') v = x < .5 ? 1 : -1;
        else if (n[3] === 'sawtooth') v = 2 * x - 1;
        else if (n[3] === 'triangle') v = 1 - 4 * Math.abs(x - .5);
        else v = Math.sin(2 * Math.PI * x);
        var hold = n[2] * .55, env = t < .012 ? t / .012 : (t < hold ? 1 : Math.exp(-6 * (t - hold) / Math.max(.02, n[2] - hold)));
        mix[start + i] += v * peak * env;
      }
    });
    var buf = new ArrayBuffer(44 + len * 2), d = new DataView(buf);
    function str(o, s2) { for (var k = 0; k < s2.length; k++) d.setUint8(o + k, s2.charCodeAt(k)); }
    str(0, 'RIFF'); d.setUint32(4, 36 + len * 2, true); str(8, 'WAVE'); str(12, 'fmt '); d.setUint32(16, 16, true);
    d.setUint16(20, 1, true); d.setUint16(22, 1, true); d.setUint32(24, rate, true); d.setUint32(28, rate * 2, true);
    d.setUint16(32, 2, true); d.setUint16(34, 16, true); str(36, 'data'); d.setUint32(40, len * 2, true);
    for (var j = 0; j < len; j++) d.setInt16(44 + j * 2, Math.max(-1, Math.min(1, Math.tanh(1.8 * mix[j]))) * 32767, true);
    return URL.createObjectURL(new Blob([buf], { type: 'audio/wav' }));
  }
  function prepare(key) {
    try {
      if (!audio) { audio = new Audio(); audio.loop = true; audio.preload = 'auto'; audio.setAttribute('playsinline', ''); }
      if (audioKey !== key) { audio.src = render(key); audioKey = key; }
      // Started and paused inside the tap: later it may play without a tap.
      audio.muted = true;
      var p = audio.play();
      if (p && p.then) p.then(function () { audio.muted = false; if (!timer) { audio.pause(); audio.currentTime = 0; } }).catch(function () { audio.muted = false; });
    } catch (e) {}
  }

  function unlock(key) {
    prepare(key || 'classic');
    try {
      ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
      if (ctx.resume) ctx.resume();
      if (!out) {
        var comp = ctx.createDynamicsCompressor();
        comp.threshold.value = -12; comp.knee.value = 0; comp.ratio.value = 12; comp.attack.value = .002; comp.release.value = .15;
        out = ctx.createGain(); out.gain.value = 1.6;
        out.connect(comp); comp.connect(ctx.destination);
      }
      var o = ctx.createOscillator(), g = ctx.createGain(); g.gain.value = .0001; o.connect(g); g.connect(ctx.destination); o.start(); o.stop(ctx.currentTime + .05);
    } catch (e) {}
    return true;
  }

  function play(key) {
    if (!ctx || !out) return;
    if (ctx.state !== 'running' && ctx.resume) { try { ctx.resume(); } catch (e) {} }
    var tone = TONES[key] || TONES.classic, now = ctx.currentTime + .03;
    tone.notes.forEach(function (n) {
      var o = ctx.createOscillator(), g = ctx.createGain(), t = now + n[0], len = n[2];
      o.type = n[3]; o.frequency.setValueAtTime(n[1], t);
      if (n[4]) o.frequency.linearRampToValueAtTime(n[4], t + len);
      var peak = n[3] === 'square' || n[3] === 'sawtooth' ? .55 : .95;
      g.gain.setValueAtTime(.0001, t); g.gain.exponentialRampToValueAtTime(peak, t + .012);
      g.gain.setValueAtTime(peak, t + Math.max(.02, len * .55)); g.gain.exponentialRampToValueAtTime(.0001, t + len);
      o.connect(g); g.connect(out); o.start(t); o.stop(t + len + .02);
    });
  }

  function vibrate() { try { if (navigator.vibrate) navigator.vibrate(VIBRATE); } catch (e) {} }

  /** Ring again and again (sound + vibration) until stop() or three minutes. */
  function ring(key, minutes) {
    stop();
    until = Date.now() + (minutes || 3) * 60000;
    var tone = TONES[key] || TONES.classic, useTrack = false;
    if (audio && audioKey === (TONES[key] ? key : 'classic')) {
      try {
        audio.muted = false; audio.volume = 1; audio.currentTime = 0;
        var p = audio.play(); useTrack = true;
        if (p && p.catch) p.catch(function () { useTrack = false; play(key); });
      } catch (e) { useTrack = false; }
    }
    (function again() {
      if (Date.now() > until) { stop(); return; }
      if (!useTrack) play(key);
      vibrate();
      timer = setTimeout(again, (tone.cycle + .9) * 1000);
    })();
  }

  function stop() {
    if (timer) clearTimeout(timer);
    timer = null;
    try { if (audio) { audio.pause(); audio.currentTime = 0; } } catch (e) {}
    try { if (navigator.vibrate) navigator.vibrate(0); } catch (e) {}
  }

  return { tones: Object.keys(TONES), unlock: unlock, prepare: prepare, play: play, vibrate: vibrate, ring: ring, stop: stop, ringing: function () { return !!timer; } };
})();
</script>
