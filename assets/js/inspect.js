/* اپ بازدید میدانی — طراحی و توسعه: یعقوب طیبی */
(function () {
  'use strict';
  const csrf = document.querySelector('meta[name=csrf-token]').content;
  let pos = null;
  function state(msg, cls) { const el = document.getElementById('geoState'); if (el) { el.textContent = msg; el.className = 'small mb-2 ' + (cls || 'text-muted'); } }
  function watch(cb) {
    if (!navigator.geolocation) { state('مرورگر شما موقعیت مکانی را پشتیبانی نمی‌کند.', 'text-danger'); return; }
    navigator.geolocation.watchPosition(function (p) {
      pos = { lat: p.coords.latitude, lng: p.coords.longitude, acc: p.coords.accuracy, t: Date.now() };
      state('موقعیت: ' + App.utm(pos.lat, pos.lng) + ' · دقت ' + Math.round(pos.acc) + ' متر', pos.acc > 100 ? 'text-warning' : 'text-success');
      if (cb) cb(pos);
    }, function (e) { state('موقعیت دریافت نشد: GPS و اجازه دسترسی به موقعیت را فعال کنید. (' + e.message + ')', 'text-danger'); },
    { enableHighAccuracy: true, maximumAge: 5000, timeout: 30000 });
  }
  function jnow() {
    const d = new Date();
    try {
      const f = new Intl.DateTimeFormat('en-u-ca-persian-nu-latn', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZone: 'Asia/Tehran' });
      const p = {}; f.formatToParts(d).forEach(x => p[x.type] = x.value);
      return p.year + '/' + p.month + '/' + p.day + ' ' + p.hour + ':' + p.minute + ':' + p.second;
    } catch (e) { return d.toISOString().replace('T', ' ').slice(0, 19); }
  }
  async function postJSON(url, data) {
    const r = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(data), credentials: 'same-origin' });
    return r.json().catch(() => ({ ok: false, message: 'خطای سرور (' + r.status + ')' }));
  }
  function dist(a, b, c, d) { const R = 6371000, t = Math.PI / 180, x = Math.sin((c - a) * t / 2) ** 2 + Math.cos(a * t) * Math.cos(c * t) * Math.sin((d - b) * t / 2) ** 2; return 2 * R * Math.asin(Math.sqrt(x)); }

  const Inspect = window.Inspect = {
    home: function () {
      watch(function (p) {
        document.querySelectorAll('#plist [data-lat]').forEach(function (el) {
          if (!el.dataset.lat) return;
          const m = dist(p.lat, p.lng, +el.dataset.lat, +el.dataset.lng);
          el.dataset.d = m; el.querySelector('.dist').textContent = m > 1000 ? (m / 1000).toFixed(1) + ' کیلومتر' : Math.round(m) + ' متر';
        });
        const list = document.getElementById('plist');
        if (list && !list.dataset.sorted) { [...list.children].sort((a, b) => (+a.dataset.d || 1e12) - (+b.dataset.d || 1e12)).forEach(e => list.appendChild(e)); list.dataset.sorted = 1; }
      });
      document.querySelectorAll('[data-checkin]').forEach(function (b) {
        b.addEventListener('click', async function () {
          if (!pos || Date.now() - pos.t > 60000) { alertBox('موقعیت هنوز دریافت نشده؛ چند ثانیه صبر کنید.'); return; }
          b.disabled = true; b.textContent = '…';
          const r = await postJSON(App.url('inspect/checkin'), { project_id: +b.dataset.checkin, lat: pos.lat, lng: pos.lng, acc: pos.acc });
          if (r.ok) { location.href = r.url; } else { alertBox(r.message); b.disabled = false; b.textContent = 'ثبت حضور'; }
        });
      });
    },

    visit: function (visitId, code) {
      const box = document.getElementById('capture');
      watch();
      setInterval(function () { if (pos) postJSON(App.url('inspect/visit/' + visitId + '/location'), { lat: pos.lat, lng: pos.lng }); }, 60000);
      if (!box) return;
      const status = document.getElementById('capStatus');
      const wbs = () => document.getElementById('capWbs').value;
      function say(m, c) { status.textContent = m; status.className = 'small mt-2 ' + (c || ''); }
      async function upload(type, blob, name, extra) {
        const fd = new FormData();
        fd.append('_csrf', csrf); fd.append('type', type); fd.append('wbs_code', wbs());
        if (pos) { fd.append('lat', pos.lat); fd.append('lng', pos.lng); }
        if (blob) fd.append('file', blob, name);
        Object.entries(extra || {}).forEach(([k, v]) => fd.append(k, v));
        say('در حال ارسال…', 'text-primary');
        try {
          const r = await fetch(App.url('inspect/visit/' + visitId + '/media'), { method: 'POST', body: fd, credentials: 'same-origin' });
          const j = await r.json();
          say(j.message, j.ok ? (j.quarantine === 'pending' ? 'text-warning' : 'text-success') : 'text-danger');
          if (j.ok) { const li = document.createElement('li'); li.className = 'list-group-item'; li.textContent = type + ' · ' + (j.utm || '') + (j.quarantine === 'pending' ? ' · قرنطینه' : ' · ثبت'); document.getElementById('mediaList').prepend(li); }
        } catch (e) { say('ارسال ناموفق: ' + e.message, 'text-danger'); }
      }
      const cs = document.getElementById('capStamped');
      if (cs) cs.addEventListener('change', async function (e) {
        for (const f of Array.from(e.target.files)) await upload('photo', f, f.name, { client_stamped: '1' });
        e.target.value = '';
      });
      document.getElementById('capPhoto').addEventListener('change', function (e) {
        const f = e.target.files[0]; if (f) upload('photo', f, f.name); e.target.value = '';
      });
      document.getElementById('capTextBtn').addEventListener('click', function () {
        const t = document.getElementById('capText'); if (!t.value.trim()) return; upload('text', null, null, { text: t.value }); t.value = '';
      });

      // video: camera frames are drawn on a canvas with date + UTM burned in, then recorded
      let rec = null, stream = null, raf = 0;
      document.getElementById('capVideoBtn').addEventListener('click', async function () {
        if (!window.MediaRecorder) { say('ضبط فیلم در این مرورگر پشتیبانی نمی‌شود (Chrome اندروید پیشنهاد می‌شود).', 'text-danger'); return; }
        try { stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment', width: { ideal: 1280 } }, audio: true }); }
        catch (e) { say('دسترسی به دوربین داده نشد: ' + e.message, 'text-danger'); return; }
        const v = document.getElementById('vSrc'), c = document.getElementById('vCanvas'), g = c.getContext('2d');
        v.srcObject = stream; await v.play();
        c.width = v.videoWidth || 1280; c.height = v.videoHeight || 720;
        document.getElementById('videoBox').style.display = '';
        const fs = Math.max(14, Math.round(c.height / 28));
        (function draw() {
          g.drawImage(v, 0, 0, c.width, c.height);
          const lines = [code + '  |  ' + jnow(), 'UTM ' + (pos ? App.utm(pos.lat, pos.lng) + '  |  ' + pos.lat.toFixed(6) + ', ' + pos.lng.toFixed(6) : 'NO LOCATION')];
          g.fillStyle = 'rgba(0,0,0,.55)'; g.fillRect(0, c.height - fs * 3.4, c.width, fs * 3.4);
          g.font = 'bold ' + fs + 'px DejaVu Sans, Arial, sans-serif'; g.direction = 'ltr'; g.textAlign = 'left';
          g.fillStyle = '#ffd600'; g.fillText(lines[0], fs * .6, c.height - fs * 1.9);
          g.fillStyle = '#fff'; g.fillText(lines[1], fs * .6, c.height - fs * .6);
          raf = requestAnimationFrame(draw);
        })();
        const out = c.captureStream(25);
        stream.getAudioTracks().forEach(t => out.addTrack(t));
        const mime = ['video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm', 'video/mp4'].find(m => MediaRecorder.isTypeSupported(m)) || '';
        const chunks = [];
        rec = new MediaRecorder(out, mime ? { mimeType: mime, videoBitsPerSecond: 1500000 } : undefined);
        rec.ondataavailable = e => e.data.size && chunks.push(e.data);
        rec.onstop = function () {
          cancelAnimationFrame(raf); stream.getTracks().forEach(t => t.stop());
          document.getElementById('videoBox').style.display = 'none';
          const type = rec.mimeType || 'video/webm';
          upload('video', new Blob(chunks, { type: type }), 'video-' + Date.now() + (type.includes('mp4') ? '.mp4' : '.webm'), { client_stamped: '1' });
        };
        rec.start(1000);
        say('در حال ضبط… (تاریخ و UTM روی تصویر درج می‌شود)', 'text-danger');
      });
      document.getElementById('vStop').addEventListener('click', function () { if (rec && rec.state !== 'inactive') rec.stop(); });

      let arec = null;
      document.getElementById('capAudioBtn').addEventListener('click', async function () {
        const b = this;
        if (arec && arec.state === 'recording') { arec.stop(); b.textContent = '🎙 صدا'; return; }
        let s; try { s = await navigator.mediaDevices.getUserMedia({ audio: true }); } catch (e) { say('دسترسی به میکروفون داده نشد.', 'text-danger'); return; }
        const ch = []; arec = new MediaRecorder(s);
        arec.ondataavailable = e => e.data.size && ch.push(e.data);
        arec.onstop = () => { s.getTracks().forEach(t => t.stop()); upload('audio', new Blob(ch, { type: arec.mimeType || 'audio/webm' }), 'voice-' + Date.now() + '.webm'); };
        arec.start(); b.textContent = '⏹ توقف ضبط صدا'; say('در حال ضبط صدا…', 'text-danger');
      });
    }
  };
  function alertBox(m) { const d = document.createElement('div'); d.className = 'alert alert-warning'; d.textContent = m; document.querySelector('main').prepend(d); window.scrollTo(0, 0); }
})();
