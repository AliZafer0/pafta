// Pafta · salt okunur paylaşım sayfası. Belirteçteki tek bölgeyi gösterir; çizim ve düzenleme yok.
(() => {
  'use strict';
  const token = document.body.dataset.paylasim || '';
  const kart = document.getElementById('kart');
  const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const sayi = (n, k = 0) => n.toLocaleString('tr-TR', { minimumFractionDigits: k, maximumFractionDigits: k });

  const map = L.map('harita', { zoomControl: true, attributionControl: true }).setView([39, 35], 6);
  L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> katkıcıları',
    referrerPolicy: 'no-referrer',
  }).addTo(map);
  map.attributionControl.setPrefix('<a href="https://leafletjs.com">Leaflet</a>');

  const alan = (m2) => (m2 >= 1e6 ? `${sayi(m2 / 1e6, 2)} km²` : m2 >= 1e4 ? `${sayi(m2 / 1e4, 2)} ha` : `${sayi(m2)} m²`);
  // küresel çevre (haversine), dış ve iç halkalar
  function cevre(geom) {
    const R = 6371008.8, rad = Math.PI / 180;
    const halka = (h) => h.reduce((t, p, i) => {
      if (!i) return 0;
      const [a, b] = [h[i - 1], p];
      const dLat = (b[1] - a[1]) * rad, dLon = (b[0] - a[0]) * rad;
      const x = Math.sin(dLat / 2) ** 2 + Math.cos(a[1] * rad) * Math.cos(b[1] * rad) * Math.sin(dLon / 2) ** 2;
      return t + 2 * R * Math.asin(Math.min(1, Math.sqrt(x)));
    }, 0);
    const polys = geom.type === 'Polygon' ? [geom.coordinates] : geom.type === 'MultiPolygon' ? geom.coordinates : [];
    return polys.flat().reduce((t, h) => t + halka(h), 0);
  }
  // küresel alan (turf.area ile aynı yöntem ve yarıçap): dış halka eksi delikler
  function alanHesap(geom) {
    const R = 6371008.8, rad = Math.PI / 180; // turf 7 ile aynı yarıçap
    const halka = (h) => {
      let t = 0;
      for (let i = 0; i < h.length - 1; i++) t += (h[i + 1][0] - h[i][0]) * rad * (2 + Math.sin(h[i][1] * rad) + Math.sin(h[i + 1][1] * rad));
      return Math.abs((t * R * R) / 2);
    };
    const polys = geom.type === 'Polygon' ? [geom.coordinates] : geom.type === 'MultiPolygon' ? geom.coordinates : [];
    return polys.reduce((t, [dis, ...delikler]) => t + halka(dis) - delikler.reduce((d, h) => d + halka(h), 0), 0);
  }
  const uzunluk = (m) => (m >= 1000 ? `${sayi(m / 1000, 2)} km` : `${sayi(m)} m`);
  const tarih = (s) => new Date(s).toLocaleDateString('tr-TR', { day: 'numeric', month: 'long', year: 'numeric' });

  function hata(baslik, metin) {
    kart.innerHTML = `<h1>${esc(baslik)}</h1><p class="hata">${esc(metin)}</p><div class="dugmeler"><a class="dugme ana" href="/">Pafta'yı aç</a></div>`;
  }

  if (!token) {
    hata('Bağlantı geçersiz', 'Bu adres bir paylaşım bağlantısına benzemiyor. Bağlantıyı eksiksiz kopyaladığından emin ol.');
    return;
  }

  fetch(`/api/v1/shared/${encodeURIComponent(token)}`, { credentials: 'omit', headers: { Accept: 'application/json' }, referrerPolicy: 'no-referrer' })
    .then(async (r) => {
      const d = await r.json().catch(() => null);
      if (!r.ok) throw Object.assign(new Error(d?.message || 'Bölge yüklenemedi.'), { status: r.status });
      return d;
    })
    .then((z) => {
      const s = z.style || {};
      const katman = L.geoJSON(z.geometry, {
        style: { color: s.color || '#1d4e89', weight: s.weight ?? 2, fillColor: s.fillColor || s.color || '#1d4e89', fillOpacity: s.fillOpacity ?? 0.25, dashArray: s.dashArray || null },
        interactive: false,
      }).addTo(map);
      map.fitBounds(katman.getBounds(), { padding: [40, 40], maxZoom: 18 });
      document.title = `${z.name} · Pafta`;
      const c = z.centroid?.coordinates;
      const merkez = Array.isArray(c) && c.length === 2 && c.every(Number.isFinite) ? c : null; // GeoJSON: [boylam, enlem]
      const etiket = (z.tags || []).map((t) => `<li>${esc(t)}</li>`).join('');
      kart.innerHTML = `
        <h1>${esc(z.name)}</h1>
        <p class="alt">${z.shared_by ? `${esc(z.shared_by)} paylaştı · ` : ''}son değişiklik ${esc(tarih(z.updated_at))}</p>
        <dl>
          <div><dt>Alan</dt><dd>${esc(alan(z.area_m2 ?? alanHesap(z.geometry)))}</dd></div>
          <div><dt>Çevre</dt><dd>${esc(uzunluk(cevre(z.geometry)))}</dd></div>
          <div><dt>Ağırlık merkezi</dt><dd class="kucuk">${merkez ? esc(`${merkez[1].toFixed(5)}, ${merkez[0].toFixed(5)}`) : '–'}</dd></div>
          <div><dt>Bağlantı bitişi</dt><dd class="kucuk">${esc(tarih(z.shared.expires_at))}</dd></div>
        </dl>
        ${etiket ? `<ul class="etiketler" aria-label="Etiketler">${etiket}</ul>` : ''}
        <div class="dugmeler">
          <button type="button" id="indir">GeoJSON indir</button>
          <a class="dugme ana" href="/">Kendi haritanı aç</a>
        </div>
        <p class="not">Bu bölge salt okunur paylaşıldı; değiştirilemez. Bağlantıyı sahibi istediği an iptal edebilir.</p>`;
      document.getElementById('indir').addEventListener('click', () => {
        const veri = { type: 'Feature', properties: { name: z.name, tags: z.tags || [], area_m2: Math.round(z.area_m2 ?? alanHesap(z.geometry)) }, geometry: z.geometry };
        const a = document.createElement('a');
        a.href = URL.createObjectURL(new Blob([JSON.stringify(veri, null, 2)], { type: 'application/geo+json' }));
        a.download = `${(z.name || 'bolge').replace(/[\\/:*?"<>|]+/g, '-').slice(0, 80)}.geojson`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 1000);
      });
    })
    .catch((err) => {
      if (err.status === 404) hata('Bağlantı geçersiz', 'Bu paylaşım bağlantısı geçersiz, süresi dolmuş ya da sahibi tarafından iptal edilmiş.');
      else if (err.status === 429) hata('Çok fazla istek', 'Biraz bekleyip sayfayı yenile.');
      else hata('Bölge yüklenemedi', err.message || 'Bağlantı kurulamadı.');
    });
})();
