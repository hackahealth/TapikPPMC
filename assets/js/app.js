/* تاپیک — پایش و کنترل پیشرفت پروژه — طراحی و توسعه: یعقوب طیبی */
(function () {
  'use strict';
  const base = (function () {
    const s = document.currentScript && document.currentScript.src;
    if (!s) return '';
    const u = new URL(s);
    return u.pathname.replace(/\/assets\/js\/app\.js.*$/, '');
  })();

  const App = window.App = {
    base: base,
    url: function (p) { return base + '/' + String(p).replace(/^\//, ''); },
    esc: function (s) { const d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; },
    filterList: function (input, sel) {
      const q = input.value.trim();
      document.querySelectorAll(sel).forEach(function (el) { el.style.display = !q || el.textContent.indexOf(q) >= 0 ? '' : 'none'; });
    },

    /** WGS84 → UTM (same formulas as App\Core\Utm) */
    utm: function (lat, lng) {
      const a = 6378137, f = 1 / 298.257223563, k0 = 0.9996, e2 = f * (2 - f), ep2 = e2 / (1 - e2);
      const zone = Math.floor((lng + 180) / 6) + 1, lon0 = ((zone - 1) * 6 - 180 + 3) * Math.PI / 180;
      const phi = lat * Math.PI / 180, lam = lng * Math.PI / 180;
      const N = a / Math.sqrt(1 - e2 * Math.sin(phi) ** 2), T = Math.tan(phi) ** 2, C = ep2 * Math.cos(phi) ** 2, A = Math.cos(phi) * (lam - lon0);
      const M = a * ((1 - e2 / 4 - 3 * e2 ** 2 / 64 - 5 * e2 ** 3 / 256) * phi - (3 * e2 / 8 + 3 * e2 ** 2 / 32 + 45 * e2 ** 3 / 1024) * Math.sin(2 * phi)
        + (15 * e2 ** 2 / 256 + 45 * e2 ** 3 / 1024) * Math.sin(4 * phi) - (35 * e2 ** 3 / 3072) * Math.sin(6 * phi));
      const E = k0 * N * (A + (1 - T + C) * A ** 3 / 6 + (5 - 18 * T + T * T + 72 * C - 58 * ep2) * A ** 5 / 120) + 500000;
      let Nn = k0 * (M + N * Math.tan(phi) * (A * A / 2 + (5 - T + 9 * C + 4 * C * C) * A ** 4 / 24 + (61 - 58 * T + T * T + 600 * C - 330 * ep2) * A ** 6 / 720));
      if (lat < 0) Nn += 10000000;
      return zone + (lat >= 0 ? 'N' : 'S') + ' E' + Math.round(E) + ' N' + Math.round(Nn);
    },

    map: function (id) {
      const cfg = window.APP_MAP || { tiles: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', center: [31.9, 54.35] };
      const map = L.map(id).setView(cfg.center, 8);
      const street = L.tileLayer(cfg.tiles, { maxZoom: 19, attribution: '© OpenStreetMap' }).addTo(map);
      const sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: 'Esri World Imagery' });
      L.control.layers({ 'نقشه': street, 'تصویر ماهواره‌ای': sat }, null, { position: 'topleft' }).addTo(map);
      L.control.scale({ imperial: false }).addTo(map);
      return map;
    },

    /** Point + polygon picker for the project form. */
    mapPicker: function (id) {
      const map = App.map(id);
      const latEl = document.getElementById('lat'), lngEl = document.getElementById('lng');
      const polyEl = document.getElementById('polygon_geojson'), utmEl = document.getElementById('utm'), areaEl = document.getElementById('areaInfo');
      const drawn = new L.FeatureGroup().addTo(map);
      let marker = null;
      const num = function (v) { return parseFloat(String(v).replace(/[۰-۹]/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'.indexOf(d); })); };

      function setPoint(lat, lng, move) {
        latEl.value = lat.toFixed(7); lngEl.value = lng.toFixed(7);
        if (marker) marker.setLatLng([lat, lng]); else marker = L.marker([lat, lng], { draggable: true }).addTo(map)
          .on('dragend', function (e) { const p = e.target.getLatLng(); setPoint(p.lat, p.lng, false); });
        utmEl.textContent = App.utm(lat, lng);
        if (move) map.setView([lat, lng], Math.max(map.getZoom(), 14));
      }
      function areaHa(latlngs) {
        const R = 6378137; let s = 0;
        for (let i = 0; i < latlngs.length; i++) {
          const p1 = latlngs[i], p2 = latlngs[(i + 1) % latlngs.length];
          s += (p2.lng - p1.lng) * Math.PI / 180 * (2 + Math.sin(p1.lat * Math.PI / 180) + Math.sin(p2.lat * Math.PI / 180));
        }
        return Math.abs(s * R * R / 2) / 10000;
      }
      function savePoly() {
        const layers = drawn.getLayers();
        if (!layers.length) { polyEl.value = ''; areaEl.textContent = 'محدوده رسم نشده است.'; return; }
        const gj = layers[0].toGeoJSON().geometry;
        polyEl.value = JSON.stringify(gj);
        areaEl.textContent = 'مساحت محدوده: ' + areaHa(layers[0].getLatLngs()[0]).toFixed(2) + ' هکتار';
        if (!latEl.value) { const c = layers[0].getBounds().getCenter(); setPoint(c.lat, c.lng, false); }
      }

      if (polyEl.value) {
        try {
          L.geoJSON(JSON.parse(polyEl.value), { style: { color: '#e07a00' } }).eachLayer(function (l) { drawn.addLayer(l); });
          map.fitBounds(drawn.getBounds(), { padding: [20, 20] });
        } catch (e) { polyEl.value = ''; }
      }
      if (latEl.value && lngEl.value) { setPoint(num(latEl.value), num(lngEl.value), !drawn.getLayers().length); }
      savePoly();

      map.addControl(new L.Control.Draw({
        position: 'topright',
        draw: { polygon: { allowIntersection: false, showArea: false, shapeOptions: { color: '#e07a00' } }, polyline: false, rectangle: { shapeOptions: { color: '#e07a00' } }, circle: false, circlemarker: false, marker: false },
        edit: { featureGroup: drawn }
      }));
      map.on(L.Draw.Event.CREATED, function (e) { drawn.clearLayers(); drawn.addLayer(e.layer); savePoly(); });
      map.on(L.Draw.Event.EDITED, savePoly);
      map.on(L.Draw.Event.DELETED, savePoly);
      map.on('click', function (e) { setPoint(e.latlng.lat, e.latlng.lng, false); });
      [latEl, lngEl].forEach(function (el) {
        el.addEventListener('change', function () {
          const a = num(latEl.value), b = num(lngEl.value);
          if (!isNaN(a) && !isNaN(b)) setPoint(a, b, true);
        });
      });
      document.getElementById('clearPoly').addEventListener('click', function () { drawn.clearLayers(); savePoly(); });
      setTimeout(function () { map.invalidateSize(); }, 200);
    }
  };

  // Leaflet.draw Persian labels
  (function () {
    if (!window.L || !L.drawLocal) return;
    const d = L.drawLocal;
    d.draw.toolbar.buttons.polygon = 'رسم محدوده چندضلعی';
    d.draw.toolbar.buttons.rectangle = 'رسم محدوده مستطیلی';
    d.draw.toolbar.actions.text = 'انصراف'; d.draw.toolbar.finish.text = 'پایان'; d.draw.toolbar.undo.text = 'حذف آخرین نقطه';
    d.draw.handlers.polygon.tooltip.start = 'برای شروع رسم کلیک کنید';
    d.draw.handlers.polygon.tooltip.cont = 'نقطه بعدی را کلیک کنید';
    d.draw.handlers.polygon.tooltip.end = 'برای بستن، روی نقطه اول کلیک کنید';
    d.draw.handlers.rectangle.tooltip.start = 'کلیک کنید و بکشید';
    d.edit.toolbar.buttons.edit = 'ویرایش محدوده'; d.edit.toolbar.buttons.remove = 'حذف محدوده';
    d.edit.toolbar.actions.save.text = 'ذخیره'; d.edit.toolbar.actions.cancel.text = 'انصراف'; d.edit.toolbar.actions.clearAll.text = 'حذف همه';
  })();

  // Photo/video lightbox: <a data-gallery="group" data-type="photo|video" data-caption="…" href="…">
  (function () {
    let box, items = [], i = 0;
    function build() {
      box = document.createElement('div');
      box.className = 'lightbox';
      box.innerHTML = '<button type="button" class="lb-close" aria-label="بستن">×</button><button type="button" class="lb-prev" aria-label="قبلی">‹</button>' +
        '<div class="lb-stage"></div><button type="button" class="lb-next" aria-label="بعدی">›</button><div class="lb-cap"></div>';
      document.body.appendChild(box);
      box.querySelector('.lb-close').onclick = close;
      box.querySelector('.lb-prev').onclick = function () { show(i - 1); };
      box.querySelector('.lb-next').onclick = function () { show(i + 1); };
      box.addEventListener('click', function (e) { if (e.target === box || e.target.classList.contains('lb-stage')) close(); });
      document.addEventListener('keydown', function (e) {
        if (!box.classList.contains('open')) return;
        if (e.key === 'Escape') close();
        else if (e.key === 'ArrowLeft') show(i + 1);
        else if (e.key === 'ArrowRight') show(i - 1);
      });
    }
    function show(n) {
      i = (n + items.length) % items.length;
      const a = items[i], st = box.querySelector('.lb-stage');
      st.innerHTML = '';
      const el = document.createElement(a.dataset.type === 'video' ? 'video' : 'img');
      el.src = a.getAttribute('href');
      if (a.dataset.type === 'video') { el.controls = true; el.autoplay = true; el.playsInline = true; }
      st.appendChild(el);
      box.querySelector('.lb-cap').textContent = (a.dataset.caption || '') + '  (' + (i + 1) + '/' + items.length + ')';
      box.querySelector('.lb-prev').style.display = box.querySelector('.lb-next').style.display = items.length > 1 ? '' : 'none';
    }
    function close() { box.classList.remove('open'); box.querySelector('.lb-stage').innerHTML = ''; document.body.style.overflow = ''; }
    document.addEventListener('click', function (e) {
      const a = e.target.closest('a[data-gallery]');
      if (!a || e.ctrlKey || e.metaKey) return;
      e.preventDefault();
      if (!box) build();
      items = Array.from(document.querySelectorAll('a[data-gallery="' + a.dataset.gallery + '"]'));
      box.classList.add('open');
      document.body.style.overflow = 'hidden';
      show(items.indexOf(a));
    });
  })();
})();
