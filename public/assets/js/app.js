/* Pafta — harita üzerinde bölge çizme, ölçme ve kaydetme arayüzü.
 * Leaflet (harita), Leaflet.draw (çizim ve köşe düzenleme), Turf.js (ölçüm). API: /api/v1/zones, /api/v1/places.
 */
'use strict';

(() => {
  // ---------- Yardımcılar ----------
  const $ = (s) => document.querySelector(s);
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
  const clone = (o) => JSON.parse(JSON.stringify(o ?? {}));
  const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)').matches;
  const num = (n, d = 0) => Number(n).toLocaleString('tr-TR', { minimumFractionDigits: d, maximumFractionDigits: d });
  const debounce = (fn, ms) => {
    let t;
    return (...a) => {
      clearTimeout(t);
      t = setTimeout(() => fn(...a), ms);
    };
  };

  /** Alan: 1 hektarın altında m², 1000 hektara kadar hektar, üstünde km². */
  function fmtArea(m2) {
    if (m2 == null || !isFinite(m2)) return '–';
    if (m2 < 10_000) return `${num(m2)} m²`;
    if (m2 < 10_000_000) return `${num(m2 / 10_000, 2)} ha`;
    return `${num(m2 / 1_000_000, 2)} km²`;
  }
  const fmtLength = (m) => (m < 1000 ? `${num(m)} m` : `${num(m / 1000, 2)} km`);
  const fmtTime = (d = new Date()) => d.toLocaleTimeString('tr-TR', { hour: '2-digit', minute: '2-digit' });

  let toastTimer = 0;
  /** Kısa bildirim. Hata bildirimi daha uzun kalır ve tıklayınca kapanır; süre metnin uzunluğuyla artar. */
  function toast(text, { hata = false } = {}) {
    const el = $('#bildirim');
    el.textContent = text;
    el.classList.toggle('hata', hata);
    el.hidden = false;
    clearTimeout(toastTimer);
    const sure = Math.min(9000, Math.max(hata ? 6000 : 2600, String(text).length * 60));
    toastTimer = setTimeout(() => (el.hidden = true), sure);
  }
  $('#bildirim').addEventListener('click', () => {
    clearTimeout(toastTimer);
    $('#bildirim').hidden = true;
  });

  async function api(url, options = {}) {
    const res = await fetch(url, { headers: { Accept: 'application/json', ...(options.body ? { 'Content-Type': 'application/json' } : {}) }, ...options });
    // Gövde okunurken istek iptal edilirse (harita yeniden kıpırdadı) iptal hatası yukarı gitmeli;
    // yutulursa boş nesne başarılı yanıt sanılır ("data.items is not iterable").
    const data = await res.json().catch((e) => {
      if (e.name === 'AbortError') throw e;
      return {};
    });
    if (!res.ok) {
      const details = Array.isArray(data.details) ? data.details : data.details && typeof data.details === 'object' ? Object.values(data.details) : null;
      const why = details?.length ? details.join('; ') : data.message || data.error || `HTTP ${res.status}`;
      throw Object.assign(new Error(why), { status: res.status, data });
    }
    return data;
  }

  // ---------- Sabitler ----------
  const PALETTE = [
    ['#1d4e89', 'Kadastro mavisi'],
    ['#2a7f9e', 'Su'],
    ['#3f6b3a', 'Orman'],
    ['#8a5a2b', 'Toprak'],
    ['#6b4c9a', 'Mor'],
    ['#4a5458', 'Grafit'],
  ];
  const DEFAULT_STYLE = { stroke: '#1d4e89', fill: '#1d4e89', weight: 2, fillOpacity: 0.18, opacity: 1, dashArray: null };

  // 81 il: ad, enlem, boylam
  const CITIES = [
    ['Adana', 37.0, 35.321], ['Adıyaman', 37.764, 38.276], ['Afyonkarahisar', 38.756, 30.538], ['Ağrı', 39.719, 43.051],
    ['Aksaray', 38.372, 34.025], ['Amasya', 40.653, 35.833], ['Ankara', 39.933, 32.86], ['Antalya', 36.897, 30.713],
    ['Ardahan', 41.11, 42.702], ['Artvin', 41.183, 41.818], ['Aydın', 37.844, 27.845], ['Balıkesir', 39.648, 27.886],
    ['Bartın', 41.636, 32.339], ['Batman', 37.889, 41.132], ['Bayburt', 40.255, 40.224], ['Bilecik', 40.141, 29.979],
    ['Bingöl', 38.885, 40.496], ['Bitlis', 38.401, 42.108], ['Bolu', 40.735, 31.609], ['Burdur', 37.72, 30.29],
    ['Bursa', 40.195, 29.06], ['Çanakkale', 40.147, 26.405], ['Çankırı', 40.602, 33.615], ['Çorum', 40.55, 34.955],
    ['Denizli', 37.776, 29.086], ['Diyarbakır', 37.914, 40.23], ['Düzce', 40.843, 31.156], ['Edirne', 41.677, 26.555],
    ['Elazığ', 38.68, 39.226], ['Erzincan', 39.75, 39.5], ['Erzurum', 39.904, 41.267], ['Eskişehir', 39.766, 30.526],
    ['Gaziantep', 37.066, 37.383], ['Giresun', 40.917, 38.39], ['Gümüşhane', 40.46, 39.481], ['Hakkari', 37.574, 43.74],
    ['Hatay', 36.206, 36.157], ['Iğdır', 39.923, 44.045], ['Isparta', 37.765, 30.554], ['İstanbul', 41.008, 28.978],
    ['İzmir', 38.424, 27.143], ['Kahramanmaraş', 37.575, 36.937], ['Karabük', 41.204, 32.627], ['Karaman', 37.176, 33.228],
    ['Kars', 40.603, 43.097], ['Kastamonu', 41.376, 33.776], ['Kayseri', 38.731, 35.478], ['Kırıkkale', 39.845, 33.516],
    ['Kırklareli', 41.735, 27.225], ['Kırşehir', 39.145, 34.163], ['Kilis', 36.716, 37.114], ['Kocaeli', 40.767, 29.94],
    ['Konya', 37.871, 32.484], ['Kütahya', 39.422, 29.983], ['Malatya', 38.355, 38.309], ['Manisa', 38.619, 27.428],
    ['Mardin', 37.312, 40.733], ['Mersin', 36.812, 34.642], ['Muğla', 37.214, 28.363], ['Muş', 38.734, 41.491],
    ['Nevşehir', 38.624, 34.714], ['Niğde', 37.969, 34.683], ['Ordu', 40.986, 37.879], ['Osmaniye', 37.074, 36.247],
    ['Rize', 41.02, 40.523], ['Sakarya', 40.781, 30.403], ['Samsun', 41.286, 36.33], ['Şanlıurfa', 37.167, 38.795],
    ['Siirt', 37.932, 41.941], ['Sinop', 42.026, 35.153], ['Sivas', 39.747, 37.018], ['Şırnak', 37.517, 42.454],
    ['Tekirdağ', 40.977, 27.511], ['Tokat', 40.313, 36.554], ['Trabzon', 41.005, 39.716], ['Tunceli', 39.107, 39.548],
    ['Uşak', 38.682, 29.408], ['Van', 38.501, 43.4], ['Yalova', 40.655, 29.281], ['Yozgat', 39.82, 34.804],
    ['Zonguldak', 41.451, 31.793],
  ];

  // ---------- Harita ----------
  const map = L.map('harita', { zoomControl: false, renderer: L.svg({ padding: 0.5 }) }).setView([36.897, 30.713], 12);
  L.control.zoom({ position: 'topleft', zoomInTitle: 'Yakınlaştır', zoomOutTitle: 'Uzaklaştır' }).addTo(map);
  L.control.scale({ position: 'bottomleft', metric: true, imperial: false }).addTo(map);
  // Altlık (harita, topoğrafya, uydu): altlik.js. OSM karo kuralı: atıf bağlantısı zorunlu; sunucu Referer'ı
  // engellememeli (Referrer-Policy).
  window.PaftaAltlik.kur(map);
  map.attributionControl.setPrefix('<a href="https://leafletjs.com">Leaflet</a>');

  const layerGroup = L.featureGroup().addTo(map);
  /** @type {Map<string, {id:string, dbId?:number, name:string, layer:L.Polygon, geometry:object, metrics:object, style:object, _saving?:Promise}>} */
  const zones = new Map();
  let selectedId = null;
  let seq = 0;
  const byDb = new Map(); // veritabanı kimliği → bölge
  const findByDbId = (dbId) => byDb.get(dbId) || null;
  // Geri al / yinele için bölgenin kalıcı tutamağı. Önbellekten düşüp yeniden çizilen ya da silinip geri getirilen
  // bölge yeni yerel kimlik ve (geri getirilince) yeni veritabanı kimliği alır; komutlar bu tutamakla onu yine bulur.
  const refsByDb = new Map(); // veritabanı kimliği → tutamak

  // Seçili bölgenin taraması: her renk için bir SVG deseni
  function hatch(color) {
    if (!/^#[0-9a-f]{6}$/i.test(color)) color = DEFAULT_STYLE.fill;
    const id = `tarama-${color.slice(1)}`;
    const svg = map.getPanes().overlayPane.querySelector('svg');
    if (svg && !svg.querySelector(`#${id}`)) {
      let defs = svg.querySelector('defs');
      if (!defs) defs = svg.insertBefore(document.createElementNS('http://www.w3.org/2000/svg', 'defs'), svg.firstChild);
      defs.insertAdjacentHTML(
        'beforeend',
        `<pattern id="${id}" width="7" height="7" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect width="7" height="7" fill="${color}" fill-opacity="0.12"/><line x1="0" y1="0" x2="0" y2="7" stroke="${color}" stroke-width="1.6" stroke-opacity="0.75"/></pattern>`,
      );
    }
    return `url(#${id})`;
  }

  function applyStyle(z) {
    const s = { ...DEFAULT_STYLE, ...z.style };
    const selected = z.id === selectedId;
    z.layer.setStyle({
      color: s.stroke,
      weight: selected ? s.weight + 1.5 : s.weight,
      opacity: 1,
      dashArray: s.dashArray || null,
      fillColor: selected ? hatch(s.fill) : s.fill,
      fillOpacity: selected ? 1 : s.fillOpacity,
    });
  }

  function metrics(geometry) {
    const f = { type: 'Feature', geometry, properties: {} };
    return {
      area: turf.area(f),
      perimeter: turf.length(turf.polygonToLine(f), { units: 'kilometers' }) * 1000,
      centroid: turf.centroid(f).geometry.coordinates,
      bbox: turf.bbox(f),
    };
  }

  /** Sunucunun sahiplik alanları; eski sunucu göndermezse ortak ve düzenlenebilir sayılır. */
  const erisim = (row) => ({ ownership: row.ownership ?? 'common', public: row.public ?? true, editable: row.editable ?? true, owner_name: row.owner_name ?? null });
  const duzenlenebilir = (z) => z?.access?.editable !== false;
  let girisYapan = null; // oturumdaki kullanıcı (hesap bölümü günceller)

  /** Koridor: çizgiden türeyen bölge; köşeleriyle değil genişliğiyle düzenlenir. */
  const koridorMu = (z) => z.meta?.buffer?.source === 'line' && Array.isArray(z.meta.buffer.line);
  function addZone({ layer, name, style, dbId, ref, shape = null, meta }) {
    const id = `z${++seq}`;
    const geometry = layer.toGeoJSON().geometry;
    const z = { id, dbId, name, layer, geometry, metrics: metrics(geometry), style: { ...DEFAULT_STYLE, ...style } };
    z.shape = shape; // daire: {type:'circle', center:[boylam, enlem], radius_m}; geometri onun çokgenidir
    if (meta !== undefined) z.meta = meta ?? {}; // sunucudaki meta (bilinmiyorsa gönderilmez, ezilmez)
    z.ref = ref ?? (dbId && refsByDb.get(dbId)) ?? { id, dbId: dbId ?? null };
    z.ref.id = id;
    if (dbId) refsByDb.set(dbId, z.ref);
    z.savedGeometry = dbId ? geometry : null; // çakışmada "geri al" buna döner
    z.savedShape = shape;
    z.okOverlaps = new Set(); // kullanıcının örtüşmesine izin verdiği bölgeler (veritabanı kimliği)
    z.conflict = null;
    zones.set(id, z);
    if (dbId) byDb.set(dbId, z);
    layerGroup.addLayer(layer);
    layer.bindTooltip(esc(name), { permanent: true, direction: 'center', className: 'bolge-etiket', interactive: false });
    layer.on('click', (e) => {
      L.DomEvent.stopPropagation(e);
      if (olcum.aktif) return olcumEkle(e.latlng); // bölgenin üstüne de nokta konabilsin
      if (!drawer) select(id);
    });
    layer.on('edit', () => {
      const before = z.geometry;
      vertexAt = performance.now();
      z.geometry = layer.toGeoJSON().geometry;
      undoStack.record({ kind: 'geometri', ref: z.ref, label: 'köşe düzenlemesi', before, after: z.geometry });
      z.metrics = metrics(z.geometry);
      if (overlapFor === id) clearOverlaps(); // eski kesişimler artık geçerli değil
      if (z.conflict) hideConflict(z); // yeni kayıt yeniden denetler
      if (selectedId === id) renderSelected();
      updateAntet();
      scheduleSave(id);
    });
    applyStyle(z);
    updateAntet();
    return z;
  }

  function removeZone(id) {
    const z = zones.get(id);
    if (!z) return;
    if (selectedId === id) select(null);
    layerGroup.removeLayer(z.layer);
    zones.delete(id);
    if (z.dbId && byDb.get(z.dbId) === z) byDb.delete(z.dbId);
    updateAntet();
  }

  function layerFromGeometry(geometry) {
    return L.geoJSON({ type: 'Feature', geometry, properties: {} }).getLayers()[0] || null;
  }

  // ---------- Seçim ve panel ----------
  function select(id, { focus = false } = {}) {
    tamponTemizle();
    const prev = zones.get(selectedId);
    if (prev) {
      prev.layer.editing?.disable();
      daireDuzenleKapat();
      selectedId = null;
      applyStyle(prev);
    }
    selectedId = id && zones.has(id) ? id : null;
    const z = zones.get(selectedId);
    if (z) {
      applyStyle(z);
      z.layer.bringToFront();
      if (!duzenlenebilir(z)) { /* başkasının açık bölgesi: yalnız görüntüleme */ }
      else if (z.shape) daireDuzenleAc(z);
      // koridor çizgisinden türer: köşeleri tek tek değil, genişliğiyle düzenlenir
      else if (!koridorMu(z)) z.layer.editing?.enable();
      if (focus) map.fitBounds(z.layer.getBounds(), { padding: [60, 60], maxZoom: 17, animate: !reduceMotion });
    }
    if (overlapFor && overlapFor !== selectedId) clearOverlaps();
    renderSelected();
    renderConflict();
    markList();
  }

  const nameInput = $('#ad');
  const saveState = $('#kayit-durum');

  // Seçimi kaldırma düğmeleri (panel başlığı ve dar ekrandaki özet çubuğu): Esc ile aynı iş.
  for (const b of document.querySelectorAll('#secim-kaldir, [data-secim-kaldir]')) b.addEventListener('click', () => select(null));
  // Dar ekranda panel haritanın altında kalır: özet çubuğundaki "Ayrıntılar" oraya götürür.
  $('#secili-ozet-ac').addEventListener('click', () => {
    $('#secili').scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' });
    nameInput.focus({ preventScroll: true });
  });
  function seciliOzet(z) {
    const kutu = $('#secili-ozet');
    kutu.hidden = !z;
    if (!z) return;
    $('#secili-ozet-ad').textContent = z.name || 'Adsız bölge';
    $('#secili-ozet-alan').textContent = fmtArea(z.metrics.area);
    $('#secili-ozet-renk').style.setProperty('--r', z.style.stroke);
  }

  function renderSelected() {
    const z = zones.get(selectedId);
    $('#secili-bos').hidden = !!z;
    $('#secili-dolu').hidden = !z;
    seciliOzet(z);
    if (!z) return;
    if (document.activeElement !== nameInput) nameInput.value = z.name;
    const [lng, lat] = z.metrics.centroid;
    $('#olcu-alan').innerHTML = `${esc(fmtArea(z.metrics.area))}${z.metrics.area >= 10_000 ? ` <small>${esc(num(z.metrics.area))} m²</small>` : ''}`;
    $('#olcu-cevre').textContent = fmtLength(z.metrics.perimeter);
    $('#olcu-merkez').textContent = `${lat.toFixed(6)}, ${lng.toFixed(6)}`;
    $('#olcu-daire').hidden = !z.shape;
    if (z.shape && document.activeElement !== yaricapInput) yaricapInput.value = z.shape.radius_m;
    $('#olcu-merkez-ad').textContent = z.shape ? 'Merkez' : 'Ağırlık merkezi';
    const tb = z.meta?.buffer;
    $('#olcu-koridor').hidden = !(tb?.source === 'line' && Array.isArray(tb.line));
    if (tb?.source === 'line' && document.activeElement !== koridorInput) koridorInput.value = Math.abs(tb.distance_m) * 2;
    $('#olcu-kaynak').hidden = tb?.source !== 'zone';
    if (tb?.source === 'zone') {
      $('#olcu-kaynak-dd').textContent = `“${tb.of_name || 'bölge'}” için ${fmtLength(Math.abs(tb.distance_m))} ${tb.distance_m < 0 ? 'içe' : 'dışa'} tampon${tb.ring ? ', halka' : ''}`;
    }
    $('#geojson').textContent = JSON.stringify(z.geometry, null, 2);
    for (const btn of document.querySelectorAll('#renkler button')) btn.setAttribute('aria-checked', String(btn.dataset.renk === z.style.stroke));
    $('#stil-dolgu').value = z.style.fillOpacity;
    $('#stil-cizgi').value = z.style.dashArray || '';
    if (!z._saving) saveState.textContent = z.dbId ? `Kayıtlı · #${z.dbId}` : 'Henüz kaydedilmedi';
    sahiplikGoster(z);
  }

  let paylasimBolge = null; // paylaşım paneli açık olan bölgenin dbId'si
  function sahiplikGoster(z) {
    const a = z.access || erisim({});
    const kutu = $('#sahiplik');
    const metin = $('#sahiplik-metin');
    const dugme = $('#gorunurluk');
    kutu.dataset.tur = z.dbId ? a.ownership : 'new';
    if (!z.dbId) metin.textContent = 'Kaydedilince ' + (girisYapan ? 'senin olur; yalnız sen görürsün.' : 'ortak olur; herkes görür.');
    else if (a.ownership === 'mine') metin.innerHTML = a.public ? '<b>Senin bölgen</b> · herkes görür, yalnız sen değiştirirsin' : '<b>Senin bölgen</b> · yalnız sen görürsün';
    else if (a.ownership === 'other') metin.innerHTML = `<b>${esc(a.owner_name || 'başka bir kullanıcı')}</b> bölgesi · yalnız görüntüleme`;
    else metin.textContent = a.editable ? 'Ortak bölge · herkes görür ve değiştirir' : 'Ortak bölge · değiştirmek için giriş yap';
    dugme.hidden = !(z.dbId && a.ownership === 'mine');
    const paylas = $('#paylas');
    paylas.hidden = dugme.hidden;
    if (paylas.hidden || paylasimBolge !== z.dbId) paylasimKapat();
    dugme.textContent = a.public ? 'Gizle' : 'Herkese aç';
    dugme.title = a.public ? 'Yalnız sen görebil' : 'Herkes görebilsin; değiştirmek yine yalnız sende';
    const salt = !duzenlenebilir(z);
    $('#secili-dolu').toggleAttribute('data-salt', salt);
    nameInput.readOnly = salt;
    $('#sil').disabled = salt;
  }

  $('#gorunurluk').addEventListener('click', async () => {
    const z = zones.get(selectedId);
    if (!z?.dbId || z.access?.ownership !== 'mine') return;
    const yeni = !z.access.public;
    try {
      const data = await api(`/api/v1/zones/${z.dbId}`, { method: 'PUT', body: JSON.stringify({ public: yeni }) });
      z.access = erisim(data);
      forget(z.dbId);
      renderSelected();
      toast(yeni ? 'Bölge artık herkese açık; değiştirmek yine yalnız sende.' : 'Bölge artık yalnız sana görünüyor.');
    } catch (err) {
      toast(`Görünürlük değişmedi: ${err.message}`, { hata: true });
    }
  });

  // Salt okunur paylaşım bağlantısı: yalnız kendi bölgen için. Bağlantı sunucuda imzalanır; iptal bütün
  // bağlantıları birden geçersiz kılar.
  function paylasimKapat() {
    paylasimBolge = null;
    $('#paylas-panel').hidden = true;
    $('#paylas').setAttribute('aria-expanded', 'false');
    $('#paylas-sonuc').hidden = true;
    $('#paylas-adres').value = '';
  }
  function paylasimDurum(etkin) {
    $('#paylas-durum').textContent = etkin
      ? 'Bu bölgenin etkin paylaşım bağlantıları var. Bağlantıyı alan herkes giriş yapmadan görebilir, değiştiremez.'
      : 'Henüz paylaşım bağlantısı yok. Bağlantıyı alan kişi bölgeyi giriş yapmadan görür, değiştiremez.';
    $('#paylas-iptal').hidden = !etkin;
  }
  $('#paylas').addEventListener('click', async () => {
    const z = zones.get(selectedId);
    if (!z?.dbId) return;
    if (paylasimBolge === z.dbId) { paylasimKapat(); return; }
    paylasimKapat();
    paylasimBolge = z.dbId;
    $('#paylas-panel').hidden = false;
    $('#paylas').setAttribute('aria-expanded', 'true');
    $('#paylas-durum').textContent = 'Durum okunuyor…';
    $('#paylas-iptal').hidden = true;
    try {
      const d = await api(`/api/v1/zones/${z.dbId}/share`);
      if (paylasimBolge === z.dbId) paylasimDurum(d.active);
    } catch (err) {
      $('#paylas-durum').textContent = `Durum okunamadı: ${err.message}`;
    }
  });
  $('#paylas-uret').addEventListener('click', async () => {
    const id = paylasimBolge;
    if (!id) return;
    try {
      const d = await api(`/api/v1/zones/${id}/share`, { method: 'POST', body: JSON.stringify({ days: Number($('#paylas-sure').value) }) });
      if (paylasimBolge !== id) return;
      $('#paylas-adres').value = new URL(d.url, location.origin).href;
      $('#paylas-sonuc').hidden = false;
      paylasimDurum(true);
      $('#paylas-durum').textContent = `Bağlantı ${new Date(d.expires_at).toLocaleDateString('tr-TR', { day: 'numeric', month: 'long', year: 'numeric' })} tarihine kadar geçerli.`;
      $('#paylas-adres').select();
    } catch (err) {
      toast(`Bağlantı üretilemedi: ${err.message}`, { hata: true });
    }
  });
  $('#paylas-kopyala').addEventListener('click', async () => {
    const adres = $('#paylas-adres').value;
    if (!adres) return;
    try {
      await navigator.clipboard.writeText(adres);
      toast('Bağlantı kopyalandı.');
    } catch {
      $('#paylas-adres').select();
      toast('Kopyalanamadı; bağlantı seçili, elle kopyalayabilirsin.');
    }
  });
  $('#paylas-iptal').addEventListener('click', async () => {
    const id = paylasimBolge;
    if (!id || !confirm('Bu bölge için üretilmiş bütün paylaşım bağlantıları geçersiz olacak. Devam edilsin mi?')) return;
    try {
      await api(`/api/v1/zones/${id}/share`, { method: 'DELETE' });
      if (paylasimBolge !== id) return;
      $('#paylas-sonuc').hidden = true;
      $('#paylas-adres').value = '';
      paylasimDurum(false);
      toast('Paylaşım bağlantıları iptal edildi.');
    } catch (err) {
      toast(`İptal edilemedi: ${err.message}`, { hata: true });
    }
  });

  $('#renkler').innerHTML = PALETTE.map(
    ([hex, name]) => `<button type="button" role="radio" aria-checked="false" aria-label="${name}" title="${name}" data-renk="${hex}" style="--r:${hex}"></button>`,
  ).join('');
  $('#renkler').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-renk]');
    const z = zones.get(selectedId);
    if (!btn || !z || btn.dataset.renk === z.style.stroke) return;
    const before = clone(z.style);
    z.style.stroke = z.style.fill = btn.dataset.renk;
    undoStack.record({ kind: 'stil', ref: z.ref, label: 'renk', before, after: clone(z.style) });
    applyStyle(z);
    renderSelected();
    scheduleSave(z.id);
    loadList();
  });
  $('#stil-dolgu').addEventListener('input', (e) => {
    const z = zones.get(selectedId);
    if (!z) return;
    const before = clone(z.style);
    z.style.fillOpacity = Number(e.target.value);
    // sürgü sürüklenirken her adım ayrı kayıt olmasın: aynı bölgenin art arda dolgu değişiklikleri birleşir
    undoStack.record({ kind: 'stil', ref: z.ref, label: 'dolgu', before, after: clone(z.style), merge: 'dolgu' });
    applyStyle(z);
    scheduleSave(z.id);
  });
  $('#stil-cizgi').addEventListener('change', (e) => {
    const z = zones.get(selectedId);
    if (!z) return;
    const before = clone(z.style);
    z.style.dashArray = e.target.value || null;
    undoStack.record({ kind: 'stil', ref: z.ref, label: 'çizgi', before, after: clone(z.style) });
    applyStyle(z);
    scheduleSave(z.id);
  });

  function commitName() {
    const z = zones.get(selectedId);
    if (!z) return;
    const name = nameInput.value.replace(/\s+/g, ' ').trim().slice(0, 190);
    if (!name) return void (nameInput.value = z.name);
    if (name === z.name) return;
    undoStack.record({ kind: 'ad', ref: z.ref, label: 'ad', before: z.name, after: name });
    z.name = name;
    z.layer.setTooltipContent(esc(name));
    scheduleSave(z.id, 0);
  }
  nameInput.addEventListener('change', commitName);
  nameInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') nameInput.blur();
    if (e.key === 'Escape') {
      nameInput.value = zones.get(selectedId)?.name ?? '';
      nameInput.blur();
    }
  });

  async function copy(text, done) {
    try {
      await navigator.clipboard.writeText(text);
      toast(done);
    } catch {
      toast('Kopyalanamadı; metni elle seçebilirsin.');
    }
  }
  $('#merkez-kopyala').addEventListener('click', () => copy($('#olcu-merkez').textContent, 'Merkez koordinatı kopyalandı.'));
  $('#geojson-kopyala').addEventListener('click', () => copy($('#geojson').textContent, 'GeoJSON kopyalandı.'));

  // ---------- Kayıt ----------
  // Aynı bölgenin kayıtları sıraya girer: ilk kayıt bitip kimlik gelmeden ikinci POST atılmaz (kopya kayıt olmaz).
  const timers = new Map();
  function scheduleSave(id, delay = 500) {
    if (!duzenlenebilir(zones.get(id))) return; // başkasının bölgesi: sunucu zaten reddeder, hiç gönderme
    clearTimeout(timers.get(id));
    timers.set(id, setTimeout(() => {
      timers.delete(id);
      save(id);
    }, delay));
  }

  function save(id) {
    const z = zones.get(id);
    if (!z) return Promise.resolve(false);
    z._saving = (z._saving || Promise.resolve()).then(() => saveNow(z)).finally(() => {
      if (z._pending === 0) z._saving = null;
    });
    z._pending = (z._pending || 0) + 1;
    return z._saving;
  }

  async function saveNow(z) {
    const mine = z.id === selectedId;
    if (mine) {
      saveState.classList.remove('hata');
      saveState.textContent = 'Kaydediliyor…';
    }
    const sent = z.geometry;
    // Sunucu kaydetmeden önce çakışmaya bakar; izin verilmemiş bir bölgeyle ortak alan varsa 409 döner, kayıt yapılmaz.
    const payload = {
      name: z.name, geometry: sent, style: z.style, // alanı sunucu geometriden hesaplar
      on_overlap: 'reject', allow_overlap_with: [...z.okOverlaps],
    };
    // meta yalnız biliniyorsa ya da biçim varsa gider: öteki alanları (içe aktarılan özellikler) ezmesin
    if (z.meta !== undefined || z.shape) {
      const { shape: _eski, ...rest } = z.meta || {};
      payload.meta = z.shape ? { ...rest, shape: z.shape } : rest;
    }
    const body = JSON.stringify(payload);
    try {
      const data = z.dbId
        ? await api(`/api/v1/zones/${z.dbId}`, { method: 'PUT', body })
        : await api('/api/v1/zones', { method: 'POST', body });
      const isNew = !z.dbId;
      z.access = erisim(data);
      z.dbId = data.id;
      z.ref.dbId = data.id;
      refsByDb.set(data.id, z.ref);
      z.savedGeometry = sent;
      z.savedShape = payload.meta ? payload.meta.shape ?? null : z.shape;
      if (payload.meta) z.meta = payload.meta;
      if (z.conflict) hideConflict(z);
      byDb.set(z.dbId, z);
      z.savedAt = performance.now();
      cache.own += 1;
      forget(z.dbId); // önbellekteki satır eskidi; görünen alan yüklenince tazesi gelir
      if (z.id === selectedId) saveState.textContent = `Kaydedildi · ${fmtTime()}`;
      if (isNew) loadList();
      return true;
    } catch (err) {
      if (err.status === 409 && err.data?.error === 'overlap') {
        // Bu arada geometri yine değiştiyse uyarı eskidir; sıradaki kayıt yeniden denetler.
        if (z.geometry === sent) showConflict(z, err.data);
        return false;
      }
      if (z.id === selectedId) {
        saveState.classList.add('hata');
        saveState.textContent = `Kaydedilemedi: ${err.message}`;
      } else {
        toast(`${z.name} kaydedilemedi: ${err.message}`, { hata: true });
      }
      return false;
    } finally {
      z._pending -= 1;
    }
  }

  // ---------- Silme ----------
  const deleteDialog = $('#sil-onay');
  function askDelete(id) {
    const z = zones.get(id);
    if (!z) return;
    $('#sil-metin').textContent = `"${z.name}" (${fmtArea(z.metrics.area)}) kalıcı olarak silinecek.`;
    deleteDialog.returnValue = '';
    deleteDialog.showModal();
    deleteDialog.addEventListener('close', () => deleteDialog.returnValue === 'sil' && deleteZone(id), { once: true });
  }
  /** Bölgeyi sunucudan ve haritadan siler. record: geçmişe yazılsın mı (geri alma kendi işini yazmaz). */
  async function deleteZone(id, { record = true, quiet = false } = {}) {
    const z = zones.get(id);
    if (!z) return false;
    clearTimeout(timers.get(id));
    if (timers.has(id)) await save(id); // bekleyen düzenleme önce yazılsın: geri alınca aynısı gelsin
    timers.delete(id);
    await z._saving;
    const snapshot = { name: z.name, geometry: z.geometry, style: clone(z.style), shape: z.shape };
    try {
      if (z.dbId) {
        await api(`/api/v1/zones/${z.dbId}`, { method: 'DELETE' });
        cache.own += 1;
        forget(z.dbId);
      }
      removeZone(id);
      if (record) undoStack.record({ kind: 'sil', ref: z.ref, label: `${z.name} silme`, snapshot });
      if (!quiet) toast(`${z.name} silindi.${record ? ' Ctrl+Z ile geri alabilirsin.' : ''}`);
      loadList();
      return true;
    } catch (err) {
      toast(err.status === 404 ? 'Bölge zaten silinmiş.' : `Silinemedi: ${err.message}`, { hata: true });
      if (err.status === 404) {
        removeZone(id);
        loadList();
        return true;
      }
      return false;
    }
  }
  $('#sil').addEventListener('click', () => askDelete(selectedId));

  // Leaflet.draw'ın imleç yanı ipuçları
  Object.assign(L.drawLocal.draw.handlers.circle, { radius: 'Yarıçap', tooltip: { start: 'Merkeze bas ve sürükle.' } });
  L.drawLocal.draw.handlers.simpleshape.tooltip.end = 'Bırakınca biter.';
  L.drawLocal.draw.handlers.rectangle.tooltip.start = 'Bir köşeye bas ve sürükle.';
  Object.assign(L.drawLocal.draw.handlers.polygon.tooltip, { start: 'İlk köşeyi tıkla.', cont: 'Sonraki köşeyi tıkla.', end: 'Sonraki köşe ya da bitirmek için ilk nokta.' });
  L.drawLocal.draw.handlers.polyline.error = '<strong>Olmaz:</strong> kenarlar kesişemez.';

  // ---------- Daire ----------
  // Daire, merkezinden her yöne yarıçap kadar giden 96 noktalı jeodezik çokgen olarak saklanır: alan, çakışma
  // ve dışa aktarma çokgenle çalışır. Merkez ve yarıçap meta.shape'te durur; düzenleme onlarla yapılır.
  const DUNYA_R = 6371008.8;
  const DAIRE_KOSE = 96;
  const DAIRE_MAX = 1_000_000;
  function daireGeometri([lon, lat], r, n = DAIRE_KOSE) {
    const d = r / DUNYA_R;
    const p1 = (lat * Math.PI) / 180;
    const l1 = (lon * Math.PI) / 180;
    const ring = [];
    for (let i = 0; i < n; i++) {
      const b = ((360 - (i * 360) / n) * Math.PI) / 180; // saat yönünün tersine: GeoJSON dış halka kuralı
      const p2 = Math.asin(Math.sin(p1) * Math.cos(d) + Math.cos(p1) * Math.sin(d) * Math.cos(b));
      const l2 = l1 + Math.atan2(Math.sin(b) * Math.sin(d) * Math.cos(p1), Math.cos(d) - Math.sin(p1) * Math.sin(p2));
      ring.push([+((l2 * 180) / Math.PI).toFixed(7), +((p2 * 180) / Math.PI).toFixed(7)]);
    }
    ring.push(ring[0]);
    return { type: 'Polygon', coordinates: [ring] };
  }
  const daireBicim = (latlng, r) => ({
    type: 'circle',
    center: [+latlng.lng.toFixed(7), +latlng.lat.toFixed(7)],
    radius_m: Math.round(Math.min(DAIRE_MAX, Math.max(0.5, r)) * 100) / 100,
  });
  const coordsOf = (g) => L.GeoJSON.coordsToLatLngs(g.coordinates, g.type === 'MultiPolygon' ? 2 : 1);

  /** Seçili dairenin merkez ve yarıçap tutamaçları: görünmez bir L.Circle'ın Leaflet.draw düzenleyicisi. */
  let daireTutamac = null;
  function daireDuzenleAc(z) {
    daireDuzenleKapat();
    const [lon, lat] = z.shape.center;
    const c = L.circle([lat, lon], { radius: z.shape.radius_m, opacity: 0, fillOpacity: 0, interactive: false });
    c.addTo(map);
    c.editing.enable();
    const izle = (e) => {
      if (e.layer !== c) return;
      z.layer.setLatLngs(coordsOf(daireGeometri([c.getLatLng().lng, c.getLatLng().lat], c.getRadius())));
    };
    map.on('draw:editmove draw:editresize', izle);
    c.on('edit', () => {
      const shape = daireBicim(c.getLatLng(), c.getRadius());
      daireUygula(z, shape, 'daire düzenlemesi');
    });
    daireTutamac = { c, z, izle };
  }
  function daireDuzenleKapat() {
    if (!daireTutamac) return;
    map.off('draw:editmove draw:editresize', daireTutamac.izle);
    daireTutamac.c.editing.disable();
    map.removeLayer(daireTutamac.c);
    daireTutamac = null;
  }
  /** Bölgenin biçimini ve geometrisini değiştirir, geçmişe yazar, kaydeder. shape null: düz çokgen. */
  function daireUygula(z, shape, label, geometry = shape ? daireGeometri(shape.center, shape.radius_m) : z.geometry) {
    const before = z.geometry;
    const shapeBefore = z.shape;
    vertexAt = performance.now();
    restoreGeometry(z, geometry, shape);
    undoStack.record({ kind: 'geometri', ref: z.ref, label, before, after: geometry, shapeBefore, shapeAfter: shape });
    if (overlapFor === z.id) clearOverlaps();
    if (z.conflict) hideConflict(z);
    scheduleSave(z.id);
  }
  const yaricapInput = $('#yaricap');
  yaricapInput.addEventListener('change', () => {
    const z = zones.get(selectedId);
    const r = Number(yaricapInput.value.replace(',', '.'));
    if (!z?.shape) return;
    if (!(r >= 0.5 && r <= DAIRE_MAX)) {
      toast(`Yarıçap 0,5 m ile ${num(DAIRE_MAX / 1000)} km arasında olmalı.`);
      yaricapInput.value = z.shape.radius_m;
      return;
    }
    const [lng, lat] = z.shape.center;
    daireUygula(z, daireBicim(L.latLng(lat, lng), r), 'yarıçap');
  });
  yaricapInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') yaricapInput.blur();
  });
  $('#cokgene').addEventListener('click', () => {
    const z = zones.get(selectedId);
    if (!z?.shape) return;
    // 96 köşe elle düzenlemeye fazla: 32 köşeli çokgene iner
    daireUygula(z, null, 'çokgene çevirme', daireGeometri(z.shape.center, z.shape.radius_m, 32));
    toast('Daire 32 köşeli çokgene çevrildi; köşelerini sürükleyebilirsin.');
  });

  // ---------- Tampon bölge ve koridor ----------
  // turf.buffer geometriyi merkezine göre azimut eşuzaklık izdüşümüne çevirir, JSTS ile tamponlar ve geri çevirir:
  // girinti çıkıntılar, birleşen kollar ve içe tamponda bölünen parçalar doğru çözülür. Negatif mesafe içe doğrudur.
  const TAMPON_MAX = 100_000;      // m; sunucudaki sınırla aynı
  const TAMPON_KOSE = 5_000;       // sunucu 10 000 kabul eder; payı kalsın
  const KORIDOR_NOKTA = 300;
  let koridorGenislik = 20;
  const ozellik = (geometry) => ({ type: 'Feature', geometry, properties: {} });
  const koseSayisi = (g) => (g.type === 'Polygon' ? [g.coordinates] : g.coordinates).flat().reduce((t, h) => t + h.length, 0);
  const yuvarla = (g) => JSON.parse(JSON.stringify(g, (k, v) => (typeof v === 'number' ? +v.toFixed(7) : v)));

  /** Geometrinin d metrelik tamponu (Polygon ya da MultiPolygon); halka: kaynak bölge çıkarılır. Sonuç yoksa null. */
  function tamponGeometri(geometry, d, halka = false) {
    let f = turf.buffer(ozellik(geometry), d, { units: 'meters', steps: 8 });
    if (!f?.geometry) return null;
    if (halka) {
      // dışa: tampon − bölge (bölgeyi saran şerit); içe: bölge − tampon (kenar boyunca şerit)
      f = turf.difference(turf.featureCollection(d > 0 ? [f, ozellik(geometry)] : [ozellik(geometry), f]));
      if (!f?.geometry) return null;
    }
    let g = f.geometry;
    if (g.type !== 'Polygon' && g.type !== 'MultiPolygon') return null;
    // çok köşeli sonuç: sunucu sınırının altına inene dek sadeleştir
    for (let tol = 1e-6; koseSayisi(g) > TAMPON_KOSE && tol < 0.1; tol *= 2) {
      g = turf.simplify(ozellik(f.geometry), { tolerance: tol, highQuality: true }).geometry;
    }
    return yuvarla(g);
  }

  const tamponM = $('#tampon-m');
  const tamponYon = $('#tampon-yon');
  const tamponHalka = $('#tampon-halka');
  const tamponBilgi = $('#tampon-bilgi');
  const tamponKatman = L.layerGroup().addTo(map);
  let tamponZaman = 0;
  function tamponTemizle() {
    clearTimeout(tamponZaman);
    tamponKatman.clearLayers();
    if (tamponBilgi) tamponBilgi.textContent = '';
  }
  function tamponGirdisi() {
    const m = Number(tamponM.value.replace(',', '.'));
    if (!(m > 0 && m <= TAMPON_MAX)) return null;
    return { d: tamponYon.value === 'ic' ? -m : m, halka: tamponHalka.checked };
  }
  function tamponOnizle() {
    tamponTemizle();
    const z = zones.get(selectedId);
    const gir = tamponGirdisi();
    if (!z) return;
    if (!gir) return void (tamponBilgi.textContent = `Mesafe 0 ile ${num(TAMPON_MAX / 1000)} km arasında olmalı.`);
    const g = tamponGeometri(z.geometry, gir.d, gir.halka);
    if (!g) return void (tamponBilgi.textContent = 'Bu mesafede içe tampon bölgeyi tümüyle siliyor.');
    L.geoJSON(ozellik(g), {
      interactive: false,
      style: { color: z.style.stroke, weight: 2, dashArray: '6 6', fillColor: z.style.stroke, fillOpacity: 0.08 },
    }).addTo(tamponKatman);
    const parca = g.type === 'MultiPolygon' ? ` · ${g.coordinates.length} parça` : '';
    tamponBilgi.textContent = `Önizleme: ${fmtArea(turf.area(g))}${parca}`;
  }
  const tamponPlanla = () => {
    clearTimeout(tamponZaman);
    tamponZaman = setTimeout(tamponOnizle, 150);
  };
  for (const el of [tamponM, tamponYon, tamponHalka]) el.addEventListener('input', tamponPlanla);
  tamponM.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') $('#tampon-olustur').click();
  });
  $('#tampon-olustur').addEventListener('click', () => {
    const z = zones.get(selectedId);
    const gir = tamponGirdisi();
    if (!z) return;
    if (!gir) return toast(`Mesafe 0 ile ${num(TAMPON_MAX / 1000)} km arasında olmalı.`);
    const g = tamponGeometri(z.geometry, gir.d, gir.halka);
    if (!g) return toast('Bu mesafede içe tampon bölgeyi tümüyle siliyor; mesafeyi küçült.');
    const ad = `${z.name} · ${fmtLength(Math.abs(gir.d))} ${gir.d < 0 ? 'içe ' : ''}tampon${gir.halka ? ' (halka)' : ''}`.slice(0, 190);
    const meta = { buffer: { source: 'zone', distance_m: gir.d, ring: gir.halka, of: z.dbId ?? null, of_name: z.name.slice(0, 190) } };
    const style = { ...clone(z.style), dashArray: '6 6', fillOpacity: Math.min(z.style.fillOpacity ?? 0.2, 0.12) };
    const yeni = addZone({ layer: layerFromGeometry(g), name: ad, style, meta });
    // tampon kaynağıyla örtüşür (halka değilse); bu bilinçli bir örtüşme
    if (z.dbId) yeni.okOverlaps.add(z.dbId);
    undoStack.record({ kind: 'ciz', ref: yeni.ref, label: `${ad} oluşturma`, snapshot: { name: ad, geometry: yeni.geometry, style: clone(yeni.style), shape: null } });
    tamponTemizle();
    select(yeni.id);
    save(yeni.id);
    toast(`Tampon bölge oluşturuldu: ${fmtArea(yeni.metrics.area)}.`);
  });

  const koridorInput = $('#koridor-m');
  koridorInput.addEventListener('change', () => {
    const z = zones.get(selectedId);
    const tb = z?.meta?.buffer;
    const w = Number(koridorInput.value.replace(',', '.'));
    if (tb?.source !== 'line') return;
    if (!(w >= 1 && w <= TAMPON_MAX * 2)) {
      toast(`Genişlik 1 m ile ${num(TAMPON_MAX * 2 / 1000)} km arasında olmalı.`);
      koridorInput.value = Math.abs(tb.distance_m) * 2;
      return;
    }
    const g = tamponGeometri({ type: 'LineString', coordinates: tb.line }, w / 2);
    if (!g) return;
    koridorGenislik = w;
    z.meta = { ...z.meta, buffer: { ...tb, distance_m: w / 2 } };
    daireUygula(z, null, 'koridor genişliği', g);
  });
  koridorInput.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') koridorInput.blur();
  });

  // ---------- Çizim ----------
  let drawer = null;
  const hint = (t) => ($('#ipucu').textContent = t);
  const shapeOptions = () => ({ color: DEFAULT_STYLE.stroke, weight: 2, fillColor: DEFAULT_STYLE.fill, fillOpacity: 0.18 });

  function setTool(name) {
    for (const b of document.querySelectorAll('[data-arac]')) b.setAttribute('aria-pressed', String(b.dataset.arac === name));
  }
  function startDraw(kind, klavyeyle = false) {
    stopDraw();
    if (olcum.aktif || olcum.noktalar.length) olcumKapat();
    select(null);
    drawer =
      kind === 'cokgen'
        ? new L.Draw.Polygon(map, { allowIntersection: false, showArea: false, shapeOptions: shapeOptions() })
        : kind === 'daire'
          ? new L.Draw.Circle(map, { showRadius: true, metric: true, feet: false, shapeOptions: shapeOptions() })
          : kind === 'koridor'
            ? new L.Draw.Polyline(map, { metric: true, feet: false, showLength: true, shapeOptions: { ...shapeOptions(), fill: false } })
            : new L.Draw.Rectangle(map, { showArea: false, shapeOptions: shapeOptions() });
    drawer.enable();
    setTool(kind);
    if (klavyeyle) klavyeKipi(true);
    cizimEylem();
    const dokunmatik = matchMedia('(pointer: coarse)').matches;
    hint(haritaEl.classList.contains('klavye') ? {
      cokgen: 'Haritayı oklarla kaydır, Boşluk nişangâha köşe koyar. Enter bitirir, Backspace son köşeyi siler, Esc vazgeçer.',
      daire: 'Nişangâhı merkeze getir, Boşluk; sonra kenara getir, Boşluk. Esc ile vazgeç.',
      koridor: `Boşluk çizginin noktalarını koyar, Enter bitirir. Koridor ${num(koridorGenislik)} m genişliğinde olur. Esc ile vazgeç.`,
    }[kind] || 'Nişangâhı bir köşeye getir, Boşluk; karşı köşeye getir, Boşluk. Esc ile vazgeç.' : dokunmatik ? {
      cokgen: 'Köşelere dokun; Bitir ile tamamla.',
      daire: 'Merkeze bas ve sürükle.',
      koridor: `Çizginin noktalarına dokun, Bitir ile tamamla. Koridor ${num(koridorGenislik)} m genişliğinde olur.`,
    }[kind] || 'Bir köşeden karşı köşeye sürükle.' : {
      cokgen: 'Köşeleri tıkla; bitirmek için ilk noktaya tıkla. Esc ile vazgeç.',
      daire: 'Merkeze bas ve sürükle; yarıçap imlecin yanında yazar. Esc ile vazgeç.',
      koridor: `Yolun, borunun ya da derenin çizgisini tıkla; bitirmek için son noktaya yeniden tıkla. Koridor ${num(koridorGenislik)} m genişliğinde olur, sonra değiştirebilirsin. Esc ile vazgeç.`,
    }[kind] || 'Sürükleyerek dikdörtgen çiz. Esc ile vazgeç.');
  }
  function stopDraw() {
    drawer?.disable();
    drawer = null;
    klavyeIlkSil();
  }
  map.on(L.Draw.Event.DRAWSTOP, () => {
    drawer = null;
    setTool(null);
    hint('');
    klavyeIlkSil();
    if (!olcum.aktif) haritaEl.classList.remove('klavye');
    cizimEylem();
  });
  map.on(L.Draw.Event.DRAWVERTEX, () => cizimEylem());

  // ---------- Klavyeyle çizim ----------
  // Fare yoksa noktalar haritanın ortasındaki nişangâha konur: oklar haritayı kaydırır (Leaflet), Boşluk nokta
  // koyar, Enter bitirir, Backspace son noktayı siler. Her adım ekran okuyucuya duyurulur.
  const haritaEl = map.getContainer();
  L.DomUtil.create('div', 'nisangah', haritaEl).setAttribute('aria-hidden', 'true');
  const haritaDuyuru = $('#harita-duyuru');
  const duyur = (m) => {
    haritaDuyuru.textContent = '';
    requestAnimationFrame(() => (haritaDuyuru.textContent = m));
  };
  const konumMetni = (p) =>
    `${num(Math.abs(p.lat), 5)}° ${p.lat >= 0 ? 'K' : 'G'}, ${num(Math.abs(p.lng), 5)}° ${p.lng >= 0 ? 'D' : 'B'}`;
  const klavye = { ilk: null, isaret: null }; // dikdörtgen ve dairenin ilk noktası
  function klavyeKipi(acik) {
    haritaEl.classList.toggle('klavye', acik);
    if (acik) haritaEl.focus({ preventScroll: true });
  }
  function klavyeIlkSil() {
    klavye.ilk = null;
    klavye.isaret?.remove();
    klavye.isaret = null;
    cizimEylem();
  }

  // Çizim eylem çubuğu: dokunmatik ekranda Enter, Backspace ve Esc yok. Çizim sürerken haritanın altında
  // "Son noktayı sil", "Bitir" ve "Vazgeç" düğmeleri durur; klavyeyle çizimde de aynı işleri görür.
  const eylemCubugu = $('#cizim-eylem');
  const eylem = (ad) => eylemCubugu.querySelector(`[data-cizim="${ad}"]`);
  function cizimEylem() {
    if (!eylemCubugu) return;
    eylemCubugu.hidden = !drawer;
    if (!drawer) return;
    const cok = cokNoktali();
    const n = cok ? drawer._markers?.length || 0 : klavye.ilk ? 1 : 0;
    eylem('sil').hidden = !cok && !haritaEl.classList.contains('klavye');
    eylem('sil').disabled = n === 0;
    eylem('bitir').hidden = !cok;
    eylem('bitir').disabled = n < (drawer.type === 'polygon' ? 3 : 2);
  }
  // Leaflet.draw dikdörtgen ve daire çizerken belgedeki her touchstart'ı engeller (sürüklemeyle çizim için);
  // o sırada dokunmadan click doğmaz. Araç şeridi ve eylem çubuğu dokunuşu işaretçi olayından alır.
  for (const kap of [eylemCubugu, document.querySelector('.araclar')]) {
    let basilan = null;
    kap?.addEventListener('pointerdown', (e) => {
      basilan = e.pointerType === 'touch' && drawer && !cokNoktali() ? e.target.closest('button') : null;
    });
    kap?.addEventListener('pointerup', (e) => {
      const b = e.target.closest('button');
      // detail: 1 → dokunuş; klavyeyle basılan düğme (detail 0) nişangâh kipini açar
      if (basilan && b === basilan && !b.disabled) b.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
      basilan = null;
    });
  }
  eylemCubugu?.addEventListener('click', (e) => {
    const ad = e.target.closest('[data-cizim]')?.dataset.cizim;
    if (ad === 'sil') sonNoktaSil();
    else if (ad === 'bitir') cizimBitir();
    else if (ad === 'vazgec') {
      stopDraw();
      $('.araclar button[tabindex="0"]')?.focus();
    }
    if (drawer && ad !== 'vazgec' && haritaEl.classList.contains('klavye')) haritaEl.focus({ preventScroll: true });
  });
  // Fare haritada kıpırdayınca nişangâh kalkar; çizim fareyle sürer.
  haritaEl.addEventListener('pointermove', (e) => e.pointerType === 'mouse' && haritaEl.classList.remove('klavye'), { passive: true });

  const cokNoktali = () => drawer && (drawer.type === 'polygon' || drawer.type === 'polyline');
  function noktaKoy() {
    const p = map.getCenter();
    if (olcum.aktif) {
      const once = olcum.noktalar.length;
      olcumEkle(p);
      if (olcum.aktif && olcum.noktalar.length > once) duyur(`${olcum.noktalar.length}. nokta. Toplam ${$('#olcum .olcum-toplam')?.textContent || ''}; ${$('#olcum small')?.textContent.replace(/\s+/g, ' ').trim() || ''}`);
      return;
    }
    if (!drawer) return;
    if (cokNoktali()) {
      const once = drawer._markers?.length || 0;
      drawer.addVertex(p);
      const n = drawer._markers?.length || 0;
      if (n === once) return duyur('Bu nokta çizgileri kesiyor; başka bir yer seç.');
      const yeter = drawer.type === 'polygon' ? n >= 3 : n >= 2;
      return duyur(`${n}. ${drawer.type === 'polygon' ? 'köşe' : 'nokta'}: ${konumMetni(p)}.${yeter ? ' Enter ile bitir.' : ''}`);
    }
    const daire = drawer.type === 'circle';
    if (!klavye.ilk) {
      klavye.ilk = p;
      queueMicrotask(cizimEylem);
      klavye.isaret = L.circleMarker(p, { radius: 5, color: '#fff', weight: 2, fillColor: getComputedStyle(document.documentElement).getPropertyValue('--secim').trim() || '#b0306a', fillOpacity: 1, interactive: false }).addTo(map);
      return duyur(daire
        ? `Merkez: ${konumMetni(p)}. Nişangâhı daire kenarına getir, Boşluk.`
        : `İlk köşe: ${konumMetni(p)}. Nişangâhı karşı köşeye getir, Boşluk.`);
    }
    const a = klavye.ilk;
    let layer;
    if (daire) {
      const r = map.distance(a, p);
      if (r < 0.5) return duyur('Yarıçap çok küçük: nişangâhı merkezden uzaklaştır.');
      layer = L.circle(a, { radius: r });
    } else {
      if (a.lat === p.lat || a.lng === p.lng) return duyur('İki köşe aynı çizgide: haritayı çapraz kaydır.');
      layer = L.rectangle(L.latLngBounds(a, p));
    }
    const d = drawer;
    klavyeIlkSil();
    map.fire(L.Draw.Event.CREATED, { layer, layerType: daire ? 'circle' : 'rectangle' });
    d.disable();
  }
  function cizimBitir() {
    if (!drawer) return;
    if (!cokNoktali()) return klavye.ilk ? noktaKoy() : duyur('Önce Boşluk ile ilk noktayı koy.');
    const n = drawer._markers?.length || 0;
    const gerek = drawer.type === 'polygon' ? 3 : 2;
    if (n < gerek) return duyur(`En az ${gerek} nokta gerekir; şimdi ${n}.`);
    const d = drawer;
    d.completeShape();
    if (drawer === d && d.enabled()) duyur('Çizim bitirilemedi: kenarlar kesişiyor olabilir.');
  }
  function sonNoktaSil() {
    if (!drawer) return;
    if (cokNoktali()) {
      if (!drawer._markers?.length) return duyur('Silinecek nokta yok.');
      drawer.deleteLastVertex();
      return duyur(`Son nokta silindi; ${drawer._markers.length} nokta kaldı.`);
    }
    if (klavye.ilk) {
      klavyeIlkSil();
      duyur('İlk nokta silindi.');
    }
  }
  map.on(L.Draw.Event.CREATED, (e) => {
    const n = zones.size + 1;
    let layer = e.layer;
    let shape = null;
    let meta = {};
    let ad = `Bölge ${n}`;
    if (e.layerType === 'circle') {
      if (layer.getRadius() < 0.5) return toast('Daire çok küçük: merkeze basıp sürükle.');
      shape = daireBicim(layer.getLatLng(), layer.getRadius());
      layer = L.polygon(coordsOf(daireGeometri(shape.center, shape.radius_m)));
    } else if (e.layerType === 'polyline') {
      const line = layer.getLatLngs().map((p) => [+p.lng.toFixed(7), +p.lat.toFixed(7)]);
      if (line.length < 2 || turf.length(turf.lineString(line), { units: 'meters' }) < 1) return toast('Koridor çizgisi çok kısa.');
      if (line.length > KORIDOR_NOKTA) return toast(`Koridor çizgisi en çok ${KORIDOR_NOKTA} nokta olabilir.`);
      const g = tamponGeometri({ type: 'LineString', coordinates: line }, koridorGenislik / 2);
      if (!g) return toast('Koridor oluşturulamadı.');
      layer = layerFromGeometry(g);
      meta = { buffer: { source: 'line', distance_m: koridorGenislik / 2, line } };
      ad = `Koridor ${n}`;
    }
    const z = addZone({ layer, name: ad, style: clone(DEFAULT_STYLE), shape, meta });
    undoStack.record({ kind: 'ciz', ref: z.ref, label: `${z.name} çizimi`, snapshot: { name: z.name, geometry: z.geometry, style: clone(z.style), shape } });
    select(z.id);
    save(z.id);
    nameInput.focus();
    nameInput.select();
  });
  // Köşe sürüklenip bırakılınca tarayıcı haritaya bir de "tık" yollar; bu seçimi düşürüp düzenlemeyi kapatmasın.
  let vertexAt = 0;
  map.on('draw:editvertex draw:editmove draw:editresize', () => (vertexAt = performance.now()));
  map.on('click', (e) => {
    if (olcum.aktif) return olcumEkle(e.latlng);
    if (performance.now() - vertexAt < 400) return;
    if (!drawer) select(null);
  });

  // ---------- Mesafe ölçme ----------
  // Tıklanan noktalar arasında jeodezik (büyük daire) uzaklık: her parçanın uzunluğu ortasında, toplam kutuda.
  // İmleç son noktadan ayrılırken canlı parça çizilir. Ölçüm bitince çizgi haritada kalır; Esc ya da Temizle siler.
  const olcum = { aktif: false, noktalar: [], imlec: null };
  const olcumKatman = L.layerGroup().addTo(map);
  const olcumKutu = $('#olcum');
  const ll = (p) => [p.lng, p.lat];
  const parca = (a, b) => turf.distance(ll(a), ll(b), { units: 'meters' });
  const YONLER = ['K', 'KKD', 'KD', 'DKD', 'D', 'DGD', 'GD', 'GGD', 'G', 'GGB', 'GB', 'BGB', 'B', 'BKB', 'KB', 'KKB'];
  function yon(a, b) {
    const d = (turf.bearing(ll(a), ll(b)) + 360) % 360;
    return `${num(d)}° ${YONLER[Math.round(d / 22.5) % 16]}`;
  }
  const olcumIpucu = () =>
    haritaEl.classList.contains('klavye')
      ? 'Haritayı oklarla kaydır, Boşluk nişangâha nokta koyar. Enter bitirir, Backspace son noktayı siler, Esc kapatır.'
      : 'Noktaları tıkla. Çift tık ya da Enter bitirir, Backspace son noktayı siler, Esc kapatır.';
  function olcumBaslat(klavyeyle = false) {
    stopDraw();
    if (klavyeyle) klavyeKipi(true);
    select(null);
    olcumTemizle();
    olcum.aktif = true;
    setTool('olc');
    map.doubleClickZoom.disable();
    $('#harita').classList.add('olcuyor');
    $('#konum').hidden = true;
    hint(olcumIpucu());
    olcumCiz();
  }
  function olcumBitir() {
    if (!olcum.aktif) return;
    olcum.aktif = false;
    olcum.imlec = null;
    setTool(null);
    // çift tıkla bitince aynı çift tık haritayı yakınlaştırmasın
    setTimeout(() => !olcum.aktif && map.doubleClickZoom.enable(), 400);
    $('#harita').classList.remove('olcuyor');
    if (!drawer) haritaEl.classList.remove('klavye');
    hint('');
    olcumCiz();
  }
  function olcumTemizle() {
    olcum.noktalar = [];
    olcum.imlec = null;
    olcumKatman.clearLayers();
    olcumKutu.hidden = true;
  }
  function olcumKapat() {
    olcumBitir();
    olcumTemizle();
  }
  function olcumEkle(latlng) {
    const son = olcum.noktalar.at(-1);
    // aynı yere ikinci tık (çift tık) ölçümü bitirir
    if (son && map.latLngToContainerPoint(son).distanceTo(map.latLngToContainerPoint(latlng)) < 5) return olcumBitir();
    olcum.noktalar.push(latlng);
    olcumCiz();
  }
  function olcumGeriAl() {
    olcum.noktalar.pop();
    olcumCiz();
  }
  function olcumCiz() {
    olcumKatman.clearLayers();
    const pts = olcum.aktif && olcum.imlec && olcum.noktalar.length ? [...olcum.noktalar, olcum.imlec] : olcum.noktalar;
    if (pts.length > 1) {
      L.polyline(pts, { color: '#1f2a2e', weight: 4, opacity: 0.25, interactive: false }).addTo(olcumKatman);
      L.polyline(pts, { color: '#b0306a', weight: 2, dashArray: '6 5', interactive: false }).addTo(olcumKatman);
      for (let i = 1; i < pts.length; i++) {
        const a = pts[i - 1], b = pts[i];
        const orta = L.latLng((a.lat + b.lat) / 2, (a.lng + b.lng) / 2);
        // tooltip değil işaretçi: katman grubu temizlenince tooltip haritada kalabiliyor
        L.marker(orta, {
          icon: L.divIcon({ className: 'olcum-etiket', html: `<span>${esc(fmtLength(parca(a, b)))}</span>`, iconSize: [0, 0] }),
          interactive: false,
          keyboard: false,
        }).addTo(olcumKatman);
      }
    }
    for (const p of olcum.noktalar) L.circleMarker(p, { radius: 4, color: '#b0306a', weight: 2, fillColor: '#fff', fillOpacity: 1, interactive: false }).addTo(olcumKatman);
    olcumKutuYaz(pts);
  }
  function olcumKutuYaz(pts) {
    if (!olcum.noktalar.length) {
      olcumKutu.hidden = !olcum.aktif;
      olcumKutu.innerHTML = '<span class="baslik">Mesafe ölçümü</span><small>İlk noktayı haritaya tıkla.</small>';
      return;
    }
    let toplam = 0;
    for (let i = 1; i < pts.length; i++) toplam += parca(pts[i - 1], pts[i]);
    const n = pts.length - 1;
    const sonParca = n > 0 ? `${esc(fmtLength(parca(pts[n - 1], pts[n])))} · ${esc(yon(pts[n - 1], pts[n]))}` : '';
    olcumKutu.hidden = false;
    olcumKutu.innerHTML = `<span class="baslik">Mesafe ölçümü${olcum.aktif ? '' : ' · bitti'}</span>
      <strong class="olcum-toplam">${esc(fmtLength(toplam))}</strong>
      <small>${n} parça${sonParca ? ` · son parça ${sonParca}` : ''}${n > 1 ? ` · baştan sona kuş uçuşu ${esc(fmtLength(parca(pts[0], pts[n])))}` : ''}</small>
      <span class="dugmeler">
        ${olcum.aktif ? '<button type="button" class="kucuk birincil" data-olcum="bitir">Bitir</button>' : '<button type="button" class="kucuk" data-olcum="surdur">Sürdür</button>'}
        <button type="button" class="kucuk" data-olcum="kopyala" ${n ? '' : 'disabled'}>GeoJSON kopyala</button>
        <button type="button" class="kucuk" data-olcum="temizle">Temizle</button>
      </span>`;
  }
  map.on('mousemove', (e) => {
    if (!olcum.aktif || !olcum.noktalar.length) return;
    olcum.imlec = e.latlng;
    olcumCiz();
  });
  map.on('mouseout', () => {
    if (!olcum.aktif || !olcum.imlec) return;
    olcum.imlec = null;
    olcumCiz();
  });
  olcumKutu.addEventListener('click', (e) => {
    const eylem = e.target.closest('[data-olcum]')?.dataset.olcum;
    if (eylem === 'bitir') olcumBitir();
    else if (eylem === 'temizle') olcumKapat();
    else if (eylem === 'surdur') {
      olcum.aktif = true;
      setTool('olc');
      map.doubleClickZoom.disable();
      $('#harita').classList.add('olcuyor');
      hint(olcumIpucu());
      olcumCiz();
    } else if (eylem === 'kopyala') {
      const geo = { type: 'Feature', properties: { uzunluk_m: Math.round(olcum.noktalar.slice(1).reduce((t, p, i) => t + parca(olcum.noktalar[i], p), 0) * 100) / 100 }, geometry: { type: 'LineString', coordinates: olcum.noktalar.map((p) => [+p.lng.toFixed(7), +p.lat.toFixed(7)]) } };
      copy(JSON.stringify(geo), 'Ölçüm GeoJSON olarak kopyalandı.');
    }
  });

  function fitAll() {
    if (!zones.size) return toast('Henüz bölge yok.');
    map.fitBounds(layerGroup.getBounds(), { padding: [50, 50], maxZoom: 16, animate: !reduceMotion });
  }
  document.querySelector('.araclar').addEventListener('click', (e) => {
    const tool = e.target.closest('[data-arac]')?.dataset.arac;
    if (tool === 'sigdir') return fitAll();
    const klavyeyle = e.detail === 0; // Enter ya da Boşluk ile basıldı
    if (tool === 'olc') return olcum.aktif ? olcumBitir() : olcumBaslat(klavyeyle);
    if (!tool) return;
    const active = document.querySelector(`[data-arac="${tool}"]`).getAttribute('aria-pressed') === 'true';
    active ? stopDraw() : startDraw(tool, klavyeyle);
  });

  // Araç şeridi tek sekme durağıdır (WAI-ARIA toolbar): araçlar arasında oklar, Home ve End.
  const araclar = [...document.querySelectorAll('.araclar button')];
  function aracDurak(hedef) {
    const acik = araclar.filter((b) => !b.disabled);
    if (!acik.includes(hedef)) hedef = acik[0];
    for (const b of araclar) b.tabIndex = b === hedef ? 0 : -1;
    return hedef;
  }
  aracDurak(araclar[0]);
  // Dar ekranda şerit yataydır (CSS); ekran okuyucuya yönü bildir.
  const darEkran = matchMedia('(max-width: 640px)');
  const yonBildir = () => document.querySelector('.araclar').setAttribute('aria-orientation', darEkran.matches ? 'horizontal' : 'vertical');
  darEkran.addEventListener('change', yonBildir);
  yonBildir();
  document.querySelector('.araclar').addEventListener('focusin', (e) => e.target.matches('button') && aracDurak(e.target));
  document.querySelector('.araclar').addEventListener('keydown', (e) => {
    const acik = araclar.filter((b) => !b.disabled);
    const i = acik.indexOf(document.activeElement);
    if (i < 0) return;
    const j = { ArrowDown: i + 1, ArrowRight: i + 1, ArrowUp: i - 1, ArrowLeft: i - 1, Home: 0, End: acik.length - 1 }[e.key];
    if (j === undefined) return;
    e.preventDefault();
    aracDurak(acik[(j + acik.length) % acik.length]).focus();
  });
  // Geri al / yinele düğmeleri devre dışı kalınca sekme durağı açık bir araca geçsin.
  new MutationObserver(() => {
    const durak = araclar.find((b) => b.tabIndex === 0);
    if (!durak || durak.disabled) aracDurak(durak);
  }).observe(document.querySelector('.araclar'), { subtree: true, attributes: true, attributeFilter: ['disabled'] });

  // Leaflet.draw köşe ve orta nokta tutamaçları role="button" taşır ama adı yoktur; ekran okuyucu için ad ver.
  new MutationObserver((kayitlar) => {
    for (const k of kayitlar) for (const n of k.addedNodes) {
      if (!(n instanceof Element)) continue;
      for (const el of n.matches('.leaflet-editing-icon') ? [n] : n.querySelectorAll('.leaflet-editing-icon')) {
        if (!el.hasAttribute('aria-label')) el.setAttribute('aria-label', el.classList.contains('leaflet-edit-move') ? 'Taşıma tutamacı' : el.classList.contains('leaflet-edit-resize') ? 'Yarıçap tutamacı' : 'Köşe tutamacı: sürükle');
      }
    }
  }).observe($('#harita'), { childList: true, subtree: true });

  // ---------- Çerçeve, antet ----------
  const STEPS = [10, 5, 2, 1, 1 / 2, 1 / 4, 1 / 6, 1 / 12, 1 / 30, 1 / 60, 1 / 120, 1 / 360, 1 / 720, 1 / 3600];
  function dms(value, step) {
    const abs = Math.abs(value) + 1e-9;
    const d = Math.floor(abs);
    const mFloat = (abs - d) * 60;
    const m = Math.floor(mFloat);
    const s = Math.round((mFloat - m) * 60);
    let out = `${d}°`;
    if (step < 1) out += `${String(m).padStart(2, '0')}′`;
    if (step < 1 / 60) out += `${String(s).padStart(2, '0')}″`;
    return out;
  }
  function drawEdges() {
    const b = map.getBounds();
    const size = map.getSize();
    const axis = (from, to, px) => {
      const span = to - from;
      const step = STEPS.find((s) => span / s >= 3 && span / s <= 12) || STEPS[STEPS.length - 1];
      const out = [];
      for (let v = Math.ceil(from / step) * step; v <= to; v += step) out.push(v);
      return { step, values: out.filter((v) => px(v) > 24 && px(v) < (px === yPx ? size.y : size.x) - 24) };
    };
    const xPx = (lng) => map.latLngToContainerPoint([b.getCenter().lat, lng]).x;
    const yPx = (lat) => map.latLngToContainerPoint([lat, b.getCenter().lng]).y;
    const top = axis(b.getWest(), b.getEast(), xPx);
    const left = axis(b.getSouth(), b.getNorth(), yPx);
    $('#kenar-ust').innerHTML = top.values
      .map((v) => `<span class="centik" style="left:${xPx(v).toFixed(1)}px">${dms(v, top.step)}</span><i class="cizik" style="left:${xPx(v).toFixed(1)}px"></i>`)
      .join('');
    $('#kenar-sol').innerHTML = left.values
      .map((v) => `<span class="centik" style="top:${yPx(v).toFixed(1)}px">${dms(v, left.step)}</span><i class="cizik" style="top:${yPx(v).toFixed(1)}px"></i>`)
      .join('');
  }

  const NICE = [500, 1000, 2000, 2500, 5000, 10000, 25000, 50000, 100000, 250000, 500000, 1000000, 2000000, 5000000, 10000000, 25000000];
  function updateAntet() {
    const c = map.getCenter();
    // ekranda 1 piksel ≈ 0,2646 mm (96 dpi); ölçek paydası = metre/piksel ÷ 0,0002646
    const mpp = (40075016.686 * Math.cos((c.lat * Math.PI) / 180)) / 2 ** (map.getZoom() + 8);
    const raw = mpp / 0.0002646;
    const scale = NICE.reduce((a, n) => (Math.abs(n - raw) < Math.abs(a - raw) ? n : a), NICE[0]);
    $('#antet-olcek').textContent = `1:${num(scale)}`;
    let nearest = CITIES[0];
    let best = Infinity;
    for (const city of CITIES) {
      const d = (city[1] - c.lat) ** 2 + ((city[2] - c.lng) * Math.cos((c.lat * Math.PI) / 180)) ** 2;
      if (d < best) [best, nearest] = [d, city];
    }
    $('#antet-ad').textContent = best < 2 ? nearest[0] : 'Türkiye';
    $('#antet-sayi').textContent = num(zones.size);
    $('#antet-alan').textContent = zones.size ? fmtArea([...zones.values()].reduce((a, z) => a + z.metrics.area, 0)) : '–';
  }
  $('#antet-tarih').textContent = new Date().toLocaleDateString('tr-TR', { day: 'numeric', month: 'short', year: 'numeric' });
  const refreshFrame = () => {
    drawEdges();
    updateAntet();
    map.getContainer().classList.toggle('etiketsiz', map.getZoom() < 12);
  };
  map.on('moveend zoomend resize', refreshFrame);
  map.on('move', drawEdges);

  // ---------- Şehir seçimi ----------
  const citySelect = $('#sehir');
  citySelect.innerHTML = '<option value="">Şehre git</option>' + [...CITIES].sort((a, b) => a[0].localeCompare(b[0], 'tr')).map((c) => `<option>${c[0]}</option>`).join('');
  citySelect.addEventListener('change', () => {
    const c = CITIES.find((x) => x[0] === citySelect.value);
    if (c) map.flyTo([c[1], c[2]], 12, { duration: reduceMotion ? 0 : 0.8 });
    citySelect.value = '';
  });

  // ---------- Kayıtlı bölgeler listesi ----------
  const list = { page: 1, q: '', last: 1 };
  let listTotal = 0; // son liste isteğindeki toplam (süzgeçli)
  let listTotalAll = 0; // süzgeçsiz toplam
  const listEl = $('#bolgeler');

  async function loadList() {
    const params = new URLSearchParams({ page: list.page, limit: 12 });
    if (list.q) params.set('q', list.q);
    try {
      const data = await api(`/api/v1/zones?${params}`);
      list.page = data.page;
      list.last = data.last_page;
      $('#liste-sayi').textContent = data.total ? `(${num(data.total)})` : '';
      listTotal = data.total;
      if (!list.q) listTotalAll = data.total;
      listEl.removeAttribute('aria-busy');
      if (list.q) $('#liste-duyuru').textContent = data.total ? `${num(data.total)} bölge bulundu` : 'Bu adla bölge yok';
      listEl.innerHTML = data.items.length
        ? data.items
            .map((row) => {
              const color = findByDbId(row.id)?.style.stroke || DEFAULT_STYLE.stroke;
              return `<li><button type="button" data-db="${row.id}"><span class="renk" style="--r:${esc(color)}"></span><span class="isim">${esc(row.name)}</span><span class="alan">${esc(fmtArea(row.area_m2))}</span></button></li>`;
            })
            .join('')
        : list.q
          ? `<li class="bos">“${esc(list.q)}” adında bölge yok. <button type="button" class="bag" data-suzgec-temizle>Süzgeci temizle</button></li>`
          : '<li class="bos">Henüz kayıtlı bölge yok.<br>Araç şeridinden bir biçim seç ya da <kbd>P</kbd> tuşuna basıp çokgen çizmeye başla.</li>';
      renderPager();
      markList();
    } catch (err) {
      listEl.removeAttribute('aria-busy');
      listEl.innerHTML = `<li class="bos hata">Liste yüklenemedi: ${esc(err.message)} <button type="button" class="bag" data-yeniden>Yeniden dene</button></li>`;
    }
  }
  function renderPager() {
    const nav = $('#sayfalar');
    if (list.last <= 1) return void (nav.innerHTML = '');
    const pages = [...new Set([1, list.page - 1, list.page, list.page + 1, list.last])].filter((p) => p >= 1 && p <= list.last).sort((a, b) => a - b);
    let html = `<button type="button" data-sayfa="${list.page - 1}" ${list.page <= 1 ? 'disabled' : ''} aria-label="Önceki sayfa">‹</button>`;
    pages.forEach((p, i) => {
      if (i && p - pages[i - 1] > 1) html += '<span aria-hidden="true">…</span>';
      html += `<button type="button" data-sayfa="${p}" ${p === list.page ? 'aria-current="page"' : ''}>${p}</button>`;
    });
    html += `<button type="button" data-sayfa="${list.page + 1}" ${list.page >= list.last ? 'disabled' : ''} aria-label="Sonraki sayfa">›</button>`;
    nav.innerHTML = html;
  }
  function markList() {
    const dbId = zones.get(selectedId)?.dbId;
    for (const b of listEl.querySelectorAll('[data-db]')) b.setAttribute('aria-current', String(Number(b.dataset.db) === dbId));
  }
  $('#sayfalar').addEventListener('click', (e) => {
    const p = Number(e.target.closest('[data-sayfa]')?.dataset.sayfa);
    if (p >= 1 && p <= list.last) {
      list.page = p;
      loadList();
    }
  });
  $('#liste-q').addEventListener(
    'input',
    debounce((e) => {
      list.q = e.target.value.trim();
      list.page = 1;
      loadList();
    }, 300),
  );
  listEl.addEventListener('click', async (e) => {
    if (e.target.closest('[data-yeniden]')) return void loadList();
    if (e.target.closest('[data-suzgec-temizle]')) {
      const q = $('#liste-q');
      q.value = '';
      list.q = '';
      list.page = 1;
      $('#liste-duyuru').textContent = '';
      q.focus();
      return void loadList();
    }
    const dbId = Number(e.target.closest('[data-db]')?.dataset.db);
    if (dbId) openDb(dbId);
  });

  /** Veritabanındaki bölgeyi seçer; haritada yoksa sunucudan getirip ekler. */
  async function openDb(dbId, { focus = true } = {}) {
    let z = findByDbId(dbId);
    if (!z) {
      try {
        const row = await api(`/api/v1/zones/${dbId}`);
        const layer = layerFromGeometry(row.geometry);
        if (!layer) throw new Error('geometri okunamadı');
        z = addZone({ layer, name: row.name, style: row.style || {}, dbId, shape: row.meta?.shape ?? null, meta: row.meta });
      } catch (err) {
        toast(`Bölge açılamadı: ${err.message}`, { hata: true });
        return null;
      }
    }
    select(z.id, { focus });
    return z;
  }

  // ---------- Kesişimler ----------
  // POST /api/v1/zones/intersections: seçili bölgenin o anki geometrisi (kaydedilmemiş düzenleme dahil) gönderilir,
  // kendisi `exclude` ile dışarıda bırakılır. Ortak alanlar haritada ayrı bir katmanda taranır.
  const overlapLayer = L.layerGroup().addTo(map);
  let overlapFor = null;
  let overlapSeq = 0;
  function clearOverlaps() {
    overlapSeq++;
    overlapLayer.clearLayers();
    overlapFor = null;
    const box = $('#kesisim-sonuc');
    box.hidden = true;
    box.innerHTML = '';
  }
  const pct = (x) => (x >= 0.995 ? 'tamamı' : x < 0.001 ? '%0,1’den az' : `%${num(x * 100, x < 0.1 ? 1 : 0)}`);
  async function findOverlaps() {
    const z = zones.get(selectedId);
    if (!z) return;
    const seq = ++overlapSeq;
    const box = $('#kesisim-sonuc');
    box.hidden = false;
    box.innerHTML = '<p>Bakılıyor…</p>';
    let data;
    try {
      data = await api('/api/v1/zones/intersections', { method: 'POST', body: JSON.stringify({ geometry: z.geometry, ...(z.dbId ? { exclude: z.dbId } : {}) }) });
    } catch (err) {
      if (seq === overlapSeq) box.innerHTML = `<p>${esc(err.status === 429 ? err.message : `Kesişimler alınamadı: ${err.message}`)}</p>`;
      return;
    }
    if (seq !== overlapSeq || selectedId !== z.id) return; // bu arada seçim değişti
    drawOverlaps(z, data.items);
    if (!data.items.length) {
      box.innerHTML = '<p>Hiçbir bölgeyle kesişmiyor.</p>';
      return;
    }
    const touch = data.items.length - data.overlapping;
    const head = [data.overlapping && `${data.overlapping} bölgeyle örtüşüyor`, touch && `${touch} bölgeye değiyor`].filter(Boolean).join(', ');
    box.innerHTML = `<p>${esc(head)}${data.truncated ? ' (ilk 200)' : ''}.</p><ol>${overlapRows(data.items)}</ol>`;
  }
  function overlapRows(items) {
    return items.map((it) => {
      const rel = it.relation === 'inside' ? 'bu bölge onun içinde' : it.relation === 'covers' ? 'onu tamamen kapsıyor' : '';
      const info = it.kind === 'overlap'
        ? `${esc(fmtArea(it.overlap_m2))} ortak · bu bölgenin ${esc(pct(it.share_of_query))}, onun ${esc(pct(it.share_of_zone))}${rel ? ` · ${rel}` : ''}`
        : 'yalnız kenarı ya da köşesi değiyor';
      const color = it.style?.stroke || DEFAULT_STYLE.stroke;
      return `<li class="${it.kind === 'touch' ? 'deger' : ''}" style="--c:${esc(color)}"><i aria-hidden="true"></i><button type="button" data-kesisim="${it.id}">${esc(it.name)}</button><small>${info}</small></li>`;
    }).join('');
  }
  function drawOverlaps(z, items) {
    overlapLayer.clearLayers();
    overlapFor = z.id;
    for (const it of items) {
      if (!it.overlap) continue;
      L.geoJSON(it.overlap, { interactive: false, style: { color: '#b0306a', weight: 1.5, dashArray: '4 3', fillColor: '#b0306a', fillOpacity: 0.32 } }).addTo(overlapLayer);
    }
  }

  // ---------- Kaydetmeden önce çakışma uyarısı ----------
  // Kayıt 409 "overlap" dönerse bölge kaydedilmez; seçili bölgenin panelinde uyarı çıkar, ortak alanlar haritada taranır.
  // "Yine de kaydet": o bölgelerle örtüşmeye izin verilir (bu oturumda yeniden sorulmaz), kayıt yinelenir.
  // "Geri al": son kaydedilen biçime döner; hiç kaydedilmemiş yeni çizim silinir.
  const conflictBox = $('#cakisma');
  function showConflict(z, data) {
    z.conflict = data;
    if (z.id === selectedId) {
      saveState.classList.add('hata');
      saveState.textContent = 'Kaydedilmedi: başka bölgeyle örtüşüyor';
      renderConflict();
    } else {
      toast(`${z.name} kaydedilmedi: ${data.message}`);
    }
  }
  function hideConflict(z) {
    z.conflict = null;
    if (z.id === selectedId) renderConflict();
  }
  function renderConflict() {
    const z = zones.get(selectedId);
    const data = z?.conflict;
    conflictBox.hidden = !data;
    if (!data) {
      conflictBox.innerHTML = '';
      if (z && overlapFor === z.id && $('#kesisim-sonuc').hidden) clearOverlaps();
      return;
    }
    const blocking = new Set(data.blocking);
    const items = data.intersections.items.filter((it) => blocking.has(it.id));
    drawOverlaps(z, items);
    conflictBox.innerHTML = `<p><strong>${esc(data.message)}</strong> Değişiklik kaydedilmedi.</p>
      <ol>${overlapRows(items)}</ol>
      <div class="dugmeler">
        <button type="button" class="kucuk birincil" data-cakisma="kaydet">Yine de kaydet</button>
        <button type="button" class="kucuk" data-cakisma="geri">${z.savedGeometry ? 'Son kayda dön' : 'Çizimi sil'}</button>
      </div>`;
  }
  conflictBox.addEventListener('click', (e) => {
    const z = zones.get(selectedId);
    const act = e.target.closest('[data-cakisma]')?.dataset.cakisma;
    const kesisim = Number(e.target.closest('[data-kesisim]')?.dataset.kesisim);
    if (kesisim) return void openDb(kesisim);
    if (!z || !z.conflict || !act) return;
    if (act === 'kaydet') {
      for (const id of z.conflict.blocking) z.okOverlaps.add(id);
      hideConflict(z);
      clearOverlaps();
      save(z.id);
    } else if (z.savedGeometry) {
      undoStack.record({ kind: 'geometri', ref: z.ref, label: 'son kayda dönüş', before: z.geometry, after: z.savedGeometry, shapeBefore: z.shape, shapeAfter: z.savedShape });
      restoreGeometry(z, z.savedGeometry, z.savedShape);
      hideConflict(z);
      clearOverlaps();
      saveState.classList.remove('hata');
      saveState.textContent = `Son kayda dönüldü · #${z.dbId}`;
    } else {
      hideConflict(z);
      clearOverlaps();
      clearTimeout(timers.get(z.id));
      undoStack.record({ kind: 'sil', ref: z.ref, label: `${z.name} çizimini silme`, snapshot: { name: z.name, geometry: z.geometry, style: clone(z.style), shape: z.shape } });
      removeZone(z.id);
      toast('Çizim silindi. Ctrl+Z ile geri alabilirsin.');
    }
  });
  /** shape verilmezse (undefined) bölgenin biçimi değişmez; null düz çokgen yapar. */
  function restoreGeometry(z, geometry, shape) {
    const editing = z.layer.editing?.enabled?.();
    if (editing) z.layer.editing.disable();
    if (shape !== undefined) z.shape = shape;
    z.layer.setLatLngs(coordsOf(geometry));
    // Leaflet.draw'ın köşe düzenleyicisi kurulurken nokta dizisini tutar; setLatLngs yeni dizi verir.
    // Bildirmezsek tutamaçlar eski köşelerde çıkar ve sürükleme eski diziyi değiştirir.
    z.layer.fire('revert-edited', { layer: z.layer });
    z.geometry = geometry;
    if (z.id === selectedId) {
      if (z.shape) daireDuzenleAc(z);
      else {
        daireDuzenleKapat();
        if (!koridorMu(z)) z.layer.editing?.enable();
      }
    } else if (editing) z.layer.editing.enable();
    z.metrics = metrics(geometry);
    renderSelected();
    updateAntet();
  }
  $('#kesisim-bul').addEventListener('click', findOverlaps);
  $('#kesisim-sonuc').addEventListener('click', (e) => {
    const id = Number(e.target.closest('[data-kesisim]')?.dataset.kesisim);
    if (id) openDb(id);
  });

  // ---------- Görünen alana göre yükleme ve istemci önbelleği ----------
  // Bölgeler haritanın görünen alanına (biraz taşkın) göre istenir: GET /api/v1/zones?bbox=…
  // Üç katman:
  //  1. Haritadaki katmanlar (zones): en çok LIVE_CAP. Taşınca görünen alanın dışındaki, en uzun süredir görülmeyenler kalkar.
  //  2. Satır önbelleği (cache.rows): sunucudan gelen satırlar, en çok ROW_CAP, en eski kullanılan önce düşer.
  //     Haritadan kalkan bölge geri dönülünce buradan, istek atılmadan çizilir.
  //  3. Kapsama kutuları (cache.covered): sınıra takılmadan tümü gelmiş kutular. Görünen alan birinin içindeyse istek gitmez.
  // Her yanıt sunucunun bölge sürümünü taşır. Sürüm bizim yazdıklarımızın ötesinde değiştiyse (başka sekme, başka kişi)
  // 2 ve 3 boşaltılır; haritadakiler yeni yanıtla uzlaştırılır: değişen yeniden çizilir, silinen kalkar.
  const VIEW_LIMIT = 500;
  const LIVE_CAP = 1200;
  const ROW_CAP = 5000;
  const cache = { rows: new Map(), covered: [], revision: null, own: 0, ctrl: null, truncated: false, fetches: 0, hits: 0 };
  const r5 = (v) => Math.round(v * 1e5) / 1e5;
  function viewBox(pad = 0.3) {
    const b = map.getBounds().pad(pad);
    const s = Math.max(-90, b.getSouth());
    const n = Math.min(90, b.getNorth());
    const width = b.getEast() - b.getWest();
    if (width >= 360) return [-180, r5(s), 180, r5(n)];
    // sonsuz kayan haritada boylamı −180…180'e sar; doğu 180'i aşarsa kutu meridyeni aşar (batı > doğu)
    const w = ((((b.getWest() + 180) % 360) + 360) % 360) - 180;
    let e = w + width;
    if (e > 180) e -= 360;
    return [r5(w), r5(s), r5(e), r5(n)];
  }
  /**
   * Kutuyu görünen genişliğin yarısına yakın, 2'nin kuvveti derecelik bir ızgaraya dışa doğru yuvarlar.
   * İleri geri kaydırınca aynı kutular istenir; kapsama kutuları birbirini daha çok içerir.
   */
  function snap(box) {
    if (box[0] > box[2]) return box;
    const cell = 2 ** Math.round(Math.log2(Math.max(1e-4, (box[2] - box[0]) / 2)));
    const lo = (v, min) => Math.max(min, Math.floor(v / cell) * cell);
    const hi = (v, max) => Math.min(max, Math.ceil(v / cell) * cell);
    return [r5(lo(box[0], -180)), r5(lo(box[1], -90)), r5(hi(box[2], 180)), r5(hi(box[3], 90))];
  }
  const parts = (b) => (b[0] > b[2] ? [[b[0], b[1], 180, b[3]], [-180, b[1], b[2], b[3]]] : [b]);
  const inside = (a, b) => a[0] <= a[2] && b[0] <= b[2] && a[0] >= b[0] && a[2] <= b[2] && a[1] >= b[1] && a[3] <= b[3];
  const meets = (a, b) => parts(a).some((p) => parts(b).some((q) => p[0] <= q[2] && p[2] >= q[0] && p[1] <= q[3] && p[3] >= q[1]));
  function rowBox(row) {
    const ring = row.bbox?.coordinates?.[0];
    if (ring?.length) {
      const xs = ring.map((c) => c[0]), ys = ring.map((c) => c[1]);
      return [Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)];
    }
    return turf.bbox({ type: 'Feature', geometry: row.geometry, properties: {} });
  }
  /** Bölge yerelde değişiyor ya da kaydediliyor mu? Öyleyse sunucudaki eski hâliyle ezilmez, haritadan kaldırılmaz. */
  const busyZone = (z) => z.id === selectedId || timers.has(z.id) || z._pending > 0;

  function remember(row) {
    cache.rows.delete(row.id);
    cache.rows.set(row.id, { row, box: rowBox(row) });
    while (cache.rows.size > ROW_CAP) {
      const [old, e] = cache.rows.entries().next().value;
      cache.rows.delete(old);
      // bu satırı içeren kapsama artık eksik
      cache.covered = cache.covered.filter((b) => !meets(b, e.box));
    }
  }
  const forget = (dbId) => cache.rows.delete(dbId);
  function invalidate() {
    cache.rows.clear();
    cache.covered = [];
  }
  function zoneFromRow(row) {
    const layer = layerFromGeometry(row.geometry);
    if (!layer) return null;
    const z = addZone({ layer, name: row.name, style: row.style || {}, dbId: row.id, shape: row.meta?.shape ?? null, meta: row.meta });
    z.access = erisim(row);
    z.stamp = row.updated_at;
    z.seen = performance.now();
    return z;
  }
  /** Önbellekteki, kutuyla kesişen ama haritada olmayan bölgeleri çizer (ağsız). */
  function materialize(box) {
    let n = 0;
    for (const [id, e] of cache.rows) {
      if (!findByDbId(id) && meets(e.box, box) && zoneFromRow(e.row)) n++;
    }
    return n;
  }
  /** Haritadaki katman sayısını sınırda tutar: görünmeyen, en uzun süredir görülmeyen önce kalkar (önbellekte kalır). */
  function evict(vis) {
    if (zones.size <= LIVE_CAP) return 0;
    const out = [...zones.values()]
      .filter((z) => z.dbId && !busyZone(z) && !meets(z.metrics.bbox, vis))
      .sort((p, q) => (p.seen ?? 0) - (q.seen ?? 0));
    let n = 0;
    while (zones.size > LIVE_CAP * 0.85 && n < out.length) removeZone(out[n++].id);
    return n;
  }
  function touch(vis) {
    const now = performance.now();
    for (const z of zones.values()) if (meets(z.metrics.bbox, vis)) z.seen = now;
  }
  /**
   * Taze yanıtla haritadakileri uzlaştırır: sunucuda değişmiş olanı yeniden çizer; kutu tam geldiyse kutuda olup
   * yanıtta olmayanı (başka yerde silinmiş) kaldırır. İstekten sonra yerelde kaydedilmiş bölgelere dokunmaz.
   */
  function reconcile(box, items, truncated, started) {
    const ids = new Set();
    for (const row of items) {
      ids.add(row.id);
      const z = findByDbId(row.id);
      if (z && z.stamp !== row.updated_at && !busyZone(z) && !((z.savedAt ?? 0) > started)) {
        removeZone(z.id);
        zoneFromRow(row);
      }
    }
    if (truncated) return;
    for (const z of [...zones.values()]) {
      if (z.dbId && !ids.has(z.dbId) && !busyZone(z) && !((z.savedAt ?? 0) > started) && inside(z.metrics.bbox, box)) removeZone(z.id);
    }
  }
  function cacheStatus(busy) {
    const el = $('#antet-sayi');
    el.setAttribute('aria-busy', String(!!busy));
    el.title = `Haritada ${num(zones.size)} · önbellekte ${num(cache.rows.size)} bölge · ${num(cache.fetches)} istek, ${num(cache.hits)} kez önbellekten`;
  }
  /** Sürüm bizim yazdıklarımızdan fazla ilerlediyse başkası değiştirmiştir. */
  function foreignChange(revision) {
    const ours = cache.revision !== null && revision === cache.revision + cache.own;
    const changed = cache.revision !== null && !ours && revision !== cache.revision;
    cache.revision = revision;
    cache.own = 0;
    return changed;
  }

  async function loadView({ force = false } = {}) {
    const vis = viewBox(0);
    touch(vis);
    // görünen alan tümü gelmiş bir kutunun içindeyse istek gerekmez: eksik katmanlar önbellekten çizilir
    if (!force && cache.covered.some((b) => inside(vis, b))) {
      cache.ctrl?.abort();
      materialize(viewBox());
      evict(vis);
      cache.hits++;
      cacheStatus(false);
      refreshFrame();
      return;
    }
    const box = snap(viewBox());
    cache.ctrl?.abort(); // haritayı kaydırmaya devam ettiyse eski isteğin yanıtı artık gereksiz
    const ctrl = (cache.ctrl = new AbortController());
    const started = performance.now();
    cacheStatus(true);
    try {
      const data = await api(`/api/v1/zones?bbox=${box.join(',')}&limit=${VIEW_LIMIT}`, { signal: ctrl.signal });
      cache.fetches++;
      if (foreignChange(data.revision)) invalidate();
      for (const row of data.items) remember(row);
      reconcile(box, data.items, data.truncated, started);
      if (!data.truncated) cache.covered = [...cache.covered.filter((b) => !inside(b, box)), box].slice(-40);
      materialize(viewBox());
      evict(viewBox(0));
      if (data.truncated && !cache.truncated) toast(`Bu alanda çok bölge var: en büyük ${num(VIEW_LIMIT)} tanesi gösteriliyor. Yakınlaştırınca ötekiler de gelir.`);
      cache.truncated = data.truncated;
    } catch (err) {
      if (err.name === 'AbortError') return;
      toast(`Bölgeler yüklenemedi: ${err.message}`, { hata: true });
    } finally {
      if (cache.ctrl === ctrl) {
        cache.ctrl = null;
        cacheStatus(false);
      }
    }
    refreshFrame();
  }
  map.on('moveend', debounce(() => loadView(), 250));

  // Sekmeye dönünce ve açıkken dakikada bir: yalnız sürüme bak, başkası değiştirdiyse görünen alanı tazele.
  async function checkRevision() {
    if (document.hidden || cache.revision === null || cache.ctrl) return;
    try {
      const { revision } = await api('/api/v1/zones?revision=1');
      if (foreignChange(revision)) {
        invalidate();
        await loadView({ force: true });
      }
    } catch {
      /* bağlantı yoksa bir sonraki denemede */
    }
  }
  document.addEventListener('visibilitychange', () => !document.hidden && checkRevision());
  setInterval(checkRevision, 60_000);

  async function loadZones({ fit = true } = {}) {
    invalidate();
    if (fit) {
      try {
        const ex = await api('/api/v1/zones?extent=1');
        if (ex.bbox) map.fitBounds([[ex.bbox[1], ex.bbox[0]], [ex.bbox[3], ex.bbox[2]]], { padding: [50, 50], maxZoom: 15, animate: false });
      } catch (err) {
        toast(`Bölgeler yüklenemedi: ${err.message}`, { hata: true });
      }
    }
    await loadView({ force: true });
  }

  // ---------- Dışa aktarma ----------
  // Dosyayı sunucu üretir (GET /api/v1/zones/export); burada yalnız kapsam seçilir. Kaydedilmemiş bölge dosyaya girmez.
  const exportDialog = $('#disa');
  const exportState = { counts: {}, query: {} };

  function exportScopes() {
    const z = zones.get(selectedId);
    const b = map.getBounds();
    const visible = [...zones.values()].filter((x) => x.dbId && b.intersects(x.layer.getBounds()));
    const r = (v) => Math.round(v * 1e5) / 1e5;
    const bbox = [Math.max(-180, r(b.getWest())), Math.max(-90, r(b.getSouth())), Math.min(180, r(b.getEast())), Math.min(90, r(b.getNorth()))].join(',');
    const saved = [...zones.values()].filter((x) => x.dbId).length;
    return {
      secili: { n: z?.dbId ? 1 : 0, label: z ? (z.dbId ? z.name : 'henüz kaydedilmedi') : 'seçili bölge yok', query: z?.dbId ? { ids: String(z.dbId) } : null },
      gorunen: { n: visible.length, query: visible.length ? { bbox } : null },
      suzulen: { n: list.q ? listTotal : 0, label: list.q ? `“${list.q}”` : 'süzgeç yok', query: list.q && listTotal ? { q: list.q } : null },
      hepsi: { n: Math.max(saved, listTotalAll), query: saved || listTotalAll ? {} : null },
    };
  }

  function renderExport() {
    const scopes = exportScopes();
    for (const [key, s] of Object.entries(scopes)) {
      const input = exportDialog.querySelector(`[name="kapsam"][value="${key}"]`);
      input.disabled = !s.query;
      $(`#disa-${key}`).textContent = key === 'secili' || (s.label && !s.n) ? s.label : s.label ? `${s.label} · ${num(s.n)}` : num(s.n);
    }
    let cur = exportDialog.querySelector('[name="kapsam"]:checked');
    if (!cur || cur.disabled) {
      cur = ['secili', 'gorunen', 'hepsi'].map((k) => exportDialog.querySelector(`[name="kapsam"][value="${k}"]`)).find((i) => !i.disabled);
      if (cur) cur.checked = true;
    }
    const bicim = exportDialog.querySelector('[name="bicim"]:checked').value;
    const notes = {
      geojson: 'GeoJSON: Pafta\'nın stili ve simplestyle renkleri birlikte yazılır. Dosya Pafta\'ya geri de aktarılabilir.',
      kml: 'KML: renkler, etiketler ve ek alanlar korunur; Google Earth ve Haritalarım doğrudan açar. Dosya Pafta\'ya geri de aktarılabilir.',
      'csv-excel': 'Alan raporu: her bölge bir satır; alan m², dönüm, hektar ve km² olarak, çevre ve merkez. Noktalı virgüllü, virgül ondalıklı; Türkçe Excel çift tıklayınca açar. Geometri yazılmaz, geri aktarılamaz.',
      csv: 'Alan raporu, standart CSV (virgül ayraç, nokta ondalık): LibreOffice, Google E-Tablolar ve betikler için. Geometri yazılmaz, geri aktarılamaz.',
    };
    $('#disa-indir').disabled = !cur;
    $('#disa-not').textContent = cur ? notes[bicim] : 'Dışa aktarılacak kayıtlı bölge yok.';
    exportState.scopes = scopes;
  }

  function openExport() {
    if (importDialog.open || exportDialog.open) return;
    exportDialog.querySelectorAll('[name="kapsam"]').forEach((i) => (i.checked = false));
    renderExport();
    exportDialog.showModal();
  }
  $('#indir').addEventListener('click', openExport);
  exportDialog.addEventListener('change', renderExport);
  exportDialog.addEventListener('close', () => {
    if (exportDialog.returnValue !== 'indir') return;
    const key = exportDialog.querySelector('[name="kapsam"]:checked')?.value;
    const query = exportState.scopes?.[key]?.query;
    if (!query) return;
    const bicim = exportDialog.querySelector('[name="bicim"]:checked').value;
    const format = bicim.startsWith('csv') ? 'csv' : bicim;
    const params = { format, ...query, ...(bicim === 'csv-excel' ? { excel: '1' } : {}) };
    const a = Object.assign(document.createElement('a'), { href: `/api/v1/zones/export?${new URLSearchParams(params)}`, download: '' });
    document.body.append(a);
    a.click();
    a.remove();
    toast(format === 'csv' ? `${num(exportState.scopes[key].n)} bölgenin alan raporu indiriliyor.` : `${num(exportState.scopes[key].n)} bölge ${format === 'kml' ? 'KML' : 'GeoJSON'} olarak indiriliyor.`);
  });

  // ---------- GeoJSON / KML içe aktarma ----------
  // Dosya önce sunucuda denenir (dry_run): hangi nesnenin neden reddedileceği raporlanır, nesneler haritada
  // kesik çizgiyle önizlenir. Kullanıcı onaylamadan hiçbir şey yazılmaz.
  const IMPORT_MAX_BYTES = 2_000_000;
  const importDialog = $('#aktar');
  const importState = { text: '', name: '', kml: false, report: null, preview: null, wouldImport: 0, busy: false };

  async function importRequest(text, { dryRun, skip, kml }) {
    const q = new URLSearchParams({ dry_run: dryRun ? '1' : '0', on_error: skip ? 'skip' : 'reject' });
    const res = await fetch(`/api/v1/zones/import?${q}`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': kml ? 'application/vnd.google-earth.kml+xml' : 'application/geo+json' },
      body: text,
    });
    const data = await res.json().catch(() => ({}));
    return { ok: res.ok, status: res.status, data };
  }

  /** Sunucunun sıraladığı biçimde nesneler (rapordaki index bu sıraya göredir). */
  function importFeatures(doc) {
    if (doc?.type === 'FeatureCollection' && Array.isArray(doc.features)) return doc.features;
    if (doc?.type === 'Feature') return [doc];
    if (doc?.type === 'Polygon' || doc?.type === 'MultiPolygon') return [{ type: 'Feature', geometry: doc, properties: {} }];
    return [];
  }

  function clearPreview() {
    importState.preview?.remove();
    importState.preview = null;
  }

  function drawPreview(doc, report) {
    clearPreview();
    const bad = new Set((report?.errors || []).map((e) => e.index));
    const group = L.featureGroup();
    importFeatures(doc).forEach((f, i) => {
      const g = f?.geometry;
      if (!g || (g.type !== 'Polygon' && g.type !== 'MultiPolygon')) return;
      try {
        const layer = L.geoJSON({ type: 'Feature', geometry: g, properties: {} }, {
          interactive: false,
          style: bad.has(i)
            ? { color: '#a3262a', weight: 2, dashArray: '4 5', fillColor: '#a3262a', fillOpacity: 0.12 }
            : { color: '#1d4e89', weight: 2, dashArray: '7 5', fillColor: '#1d4e89', fillOpacity: 0.08 },
        });
        const name = f.properties?.name ?? f.properties?.ad ?? f.properties?.title;
        if (typeof name === 'string' && name.trim()) layer.bindTooltip(esc(name.trim().slice(0, 60)), { permanent: true, direction: 'center', className: 'onizleme-etiket', interactive: false });
        group.addLayer(layer);
      } catch {
        // Bozuk koordinat: sunucu raporu zaten söyler, önizlemeyi atla.
      }
    });
    if (!group.getLayers().length) return;
    importState.preview = group.addTo(map);
    // Pencere masaüstünde sağda, telefonda altta durur; önizleme kalan alana sığdırılır.
    const box = importDialog.getBoundingClientRect();
    const mapBox = map.getContainer().getBoundingClientRect();
    const side = box.left > mapBox.left + mapBox.width / 2;
    const br = side
      ? [Math.max(60, mapBox.right - box.left + 40), 60]
      : [60, Math.max(60, mapBox.bottom - box.top + 30)];
    try {
      map.fitBounds(group.getBounds(), { paddingTopLeft: [60, 60], paddingBottomRight: br, maxZoom: 16, animate: !reduceMotion });
    } catch {
      /* geçersiz sınır kutusu */
    }
  }

  const plural = (n, word) => `${num(n)} ${word}`;

  function renderImport() {
    const r = importState.report;
    const skip = $('#aktar-atla').checked;
    const listed = r.errors.length;
    $('#aktar-ozet').innerHTML = [
      `<span><b>${num(r.total)}</b> nesne</span>`,
      `<span><b>${num(r.valid)}</b> geçerli</span>`,
      r.invalid ? `<span class="kirmizi"><b>${num(r.invalid)}</b> reddedildi</span>` : '',
      r.warning_count ? `<span><b>${num(r.warning_count)}</b> uyarı</span>` : '',
    ].join('');
    const area = importState.area;
    $('#aktar-not').textContent = r.valid
      ? `Haritada kesik çizgiyle gösterildi${r.invalid ? '; kırmızılar reddedilecek' : ''}. Geçerli bölgelerin toplam alanı ${fmtArea(area)}. Alanlar sunucuda yeniden hesaplanır.`
      : '';
    const errs = $('#aktar-hatalar');
    errs.hidden = !listed;
    errs.innerHTML = r.errors
      .map((e) => `<li><b>${num(e.index + 1)}. nesne${e.name ? ` · ${esc(e.name)}` : ''}</b>${e.errors.map(esc).join('<br>')}</li>`)
      .join('') + (r.invalid > listed ? `<li>… ve ${num(r.invalid - listed)} nesne daha</li>` : '');
    const warns = $('#aktar-uyarilar');
    warns.hidden = !r.warning_count;
    $('#aktar-uyari-baslik').textContent = `Uyarılar (${num(r.warning_count)}): bu nesneler yine alınır`;
    $('#aktar-uyari-liste').innerHTML = r.warnings
      .map((w) => `<li>${w.index == null ? '' : `${num(w.index + 1)}. nesne: `}${esc(w.message)}</li>`)
      .join('');
    $('#aktar-atla-kutu').hidden = !(r.invalid && r.valid);
    const add = $('#aktar-ekle');
    const count = r.invalid && !skip ? 0 : r.valid;
    add.disabled = importState.busy || count === 0;
    add.textContent = importState.busy
      ? 'Ekleniyor…'
      : count
        ? `${plural(count, 'bölgeyi')} ekle`
        : r.valid
          ? 'Önce reddedilenleri atla'
          : 'Eklenecek bölge yok';
  }

  function importError(text) {
    const el = $('#aktar-hata');
    el.textContent = text || '';
    el.hidden = !text;
  }

  async function readImportFile(file) {
    if (importState.busy || importDialog.open) return;
    if (/\.kmz$/i.test(file.name)) return toast('KMZ desteklenmiyor: arşivi açıp içindeki .kml dosyasını yükle.');
    const kml = /\.kml$/i.test(file.name) || /kml/i.test(file.type);
    if (!kml && !/\.(geo)?json$/i.test(file.name) && !/json/i.test(file.type)) return toast('Yalnız .geojson, .json ya da .kml dosyası alınır.');
    if (file.size > IMPORT_MAX_BYTES) return toast(`Dosya çok büyük (${num(file.size / 1e6, 1)} MB). En çok ${num(IMPORT_MAX_BYTES / 1e6)} MB.`);
    let text, doc;
    try {
      text = await file.text();
      // KML'yi sunucu çevirir; önizleme denemenin döndürdüğü GeoJSON ile çizilir.
      if (!kml) doc = JSON.parse(text);
    } catch {
      return toast('Dosya okunamadı: geçerli bir JSON değil.');
    }
    importState.busy = true;
    toast('Dosya denetleniyor…');
    let res;
    try {
      res = await importRequest(text, { dryRun: true, skip: false, kml });
    } catch {
      importState.busy = false;
      return toast('Sunucuya ulaşılamadı.');
    }
    importState.busy = false;
    const report = res.data.report;
    if (!report) {
      // Belgenin tamamı geçersiz (yanlış tür, WGS 84 dışı koordinat, çok büyük…) ya da istek reddedildi.
      return toast(res.data.message ? `Dosya alınamadı: ${res.data.message}` : `Dosya alınamadı (HTTP ${res.status}).`);
    }
    if (kml) doc = res.data.geojson;
    Object.assign(importState, {
      text,
      kml,
      name: file.name,
      report,
      wouldImport: res.data.would_import ?? 0,
      area: (res.data.zones || []).reduce((t, z) => t + (Number(z.area_m2) || 0), 0),
    });
    $('#aktar-dosya').textContent = `${file.name} · ${num(file.size / 1000, file.size < 10_000 ? 1 : 0)} KB`;
    $('#aktar-atla').checked = false;
    importError('');
    renderImport();
    $('#bildirim').hidden = true;
    importDialog.showModal();
    drawPreview(doc, report);
    const skipBox = $('#aktar-atla');
    (!$('#aktar-atla-kutu').hidden ? skipBox : !$('#aktar-ekle').disabled ? $('#aktar-ekle') : importDialog.querySelector('[value="iptal"]')).focus();
  }

  $('#aktar-atla').addEventListener('change', renderImport);

  importDialog.addEventListener('submit', async (e) => {
    if (e.submitter?.value !== 'ekle') return;
    e.preventDefault();
    if (importState.busy) return;
    importState.busy = true;
    importError('');
    renderImport();
    let res;
    try {
      res = await importRequest(importState.text, { dryRun: false, skip: $('#aktar-atla').checked, kml: importState.kml });
    } catch {
      res = { ok: false, status: 0, data: { message: 'Sunucuya ulaşılamadı.' } };
    }
    importState.busy = false;
    if (!res.ok) {
      if (res.data.report) importState.report = res.data.report;
      renderImport();
      return importError(res.data.message || `İçe aktarılamadı (HTTP ${res.status}).`);
    }
    // Önizlemenin kapsamı: yeni bölgeler oraya yerleşecek; harita oraya gidince görünen alan yüklemesi getirir.
    const target = importState.preview?.getBounds?.();
    importDialog.close('eklendi');
    if (target?.isValid()) map.fitBounds(target, { padding: [50, 50], maxZoom: 16, animate: false });
    await reloadZones();
    list.page = 1;
    loadList();
    toast(`${plural(res.data.imported, 'bölge')} eklendi.`);
  });

  importDialog.addEventListener('close', () => {
    clearPreview();
    importState.text = '';
    importState.report = null;
  });

  async function reloadZones() {
    invalidate();
    select(null);
    for (const id of [...zones.keys()]) removeZone(id);
    await loadZones({ fit: false });
  }

  const fileInput = $('#dosya');
  $('#ice-aktar').addEventListener('click', () => fileInput.click());
  fileInput.addEventListener('change', () => {
    const file = fileInput.files[0];
    fileInput.value = '';
    if (file) readImportFile(file);
  });

  // Sürükle-bırak: sayfanın herhangi bir yerine. Yalnız dosya sürüklenince katman görünür.
  const dropLayer = $('#birak');
  let dragDepth = 0;
  const hasFiles = (e) => [...(e.dataTransfer?.types || [])].includes('Files');
  document.addEventListener('dragenter', (e) => {
    if (!hasFiles(e) || importDialog.open) return;
    e.preventDefault();
    dragDepth++;
    dropLayer.hidden = false;
  });
  document.addEventListener('dragover', (e) => {
    if (!hasFiles(e)) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = importDialog.open ? 'none' : 'copy';
  });
  document.addEventListener('dragleave', (e) => {
    if (!hasFiles(e)) return;
    dragDepth = Math.max(0, dragDepth - 1);
    if (!dragDepth) dropLayer.hidden = true;
  });
  document.addEventListener('drop', (e) => {
    if (!hasFiles(e)) return;
    e.preventDefault();
    dragDepth = 0;
    dropLayer.hidden = true;
    const files = [...e.dataTransfer.files];
    if (files.length > 1) toast('Bir seferde tek dosya; ilki alındı.');
    if (files[0]) readImportFile(files[0]);
  });

  // ---------- Adres arama ----------
  // Nominatim kuralı: yazarken (otomatik tamamlama) arama yok; yalnız gönderilince.
  const results = $('#arama-sonuc');
  const pin = L.marker([0, 0], {
    icon: L.divIcon({ className: 'nokta', html: '<svg viewBox="0 0 24 24" width="28" height="28" style="stroke:#b0306a;stroke-width:2.2"><circle cx="12" cy="12" r="6" fill="#fff"/><path d="M12 1v6M12 17v6M1 12h6M17 12h6"/></svg>', iconSize: [28, 28], iconAnchor: [14, 14] }),
    keyboard: false,
  });
  let found = [];

  $('#arama').addEventListener('submit', async (e) => {
    e.preventDefault();
    const q = $('#arama-q').value.trim();
    if (q.length < 3) return;
    const provider = $('#arama-kaynak')?.value || 'osm';
    results.hidden = false;
    results.innerHTML = '<p>Aranıyor…</p>';
    try {
      const data = await api(`/api/v1/places?${new URLSearchParams({ q, provider })}`);
      found = data.items.filter((r) => r.lat != null && r.lng != null);
      results.innerHTML = found.length
        ? found.map((r, i) => `<button type="button" data-sonuc="${i}"><b>${esc(r.name)}</b><span>${esc(r.address)}</span></button>`).join('')
        : '<p>Sonuç bulunamadı. Daha genel bir ad dene.</p>';
    } catch (err) {
      results.innerHTML = `<p>${esc(err.status === 429 ? err.message : `Arama yapılamadı: ${err.message}`)}</p>`;
    }
  });
  results.addEventListener('click', (e) => {
    const r = found[Number(e.target.closest('[data-sonuc]')?.dataset.sonuc)];
    if (!r) return;
    results.hidden = true;
    pin.setLatLng([r.lat, r.lng]).addTo(map);
    map.flyTo([r.lat, r.lng], Math.max(map.getZoom(), 15), { duration: reduceMotion ? 0 : 0.8 });
    showLocation(r);
  });
  document.addEventListener('click', (e) => {
    if (!e.target.closest('#arama')) results.hidden = true;
  });

  // Noktayı içeren bölgeler sunucudan gelir (GET /api/v1/zones?point=…, ST_Contains): haritada yalnız görünen
  // bölgeler durduğu için istemci tek başına bilemez. Henüz kaydedilmemiş bölgeler istemcide denetlenir.
  // En yakın bölge ise haritadakiler arasından hesaplanır.
  let locationSeq = 0;
  async function showLocation(r) {
    const seq = ++locationSeq;
    const box = $('#konum');
    const head = `<strong class="baslik">${esc(r.name)}</strong>`;
    const close = '<button type="button" class="kapat" aria-label="Kapat"><svg class="ik" aria-hidden="true"><use href="#i-close"/></svg></button>';
    box.classList.remove('icinde');
    box.innerHTML = `${head}Bölgelere bakılıyor…${close}`;
    box.hidden = false;
    const pt = turf.point([r.lng, r.lat]);
    let server = { items: [], truncated: false };
    let failed = null;
    try {
      server = await api(`/api/v1/zones?${new URLSearchParams({ point: `${r.lng.toFixed(7)},${r.lat.toFixed(7)}` })}`);
    } catch (err) {
      failed = err;
    }
    if (seq !== locationSeq) return; // bu arada başka bir nokta soruldu
    const inside = server.items.map((row) => ({ dbId: row.id, name: row.name, area: row.area_m2, edge: row.edge }));
    for (const z of zones.values()) {
      if (z.dbId) continue;
      if (turf.booleanPointInPolygon(pt, { type: 'Feature', geometry: z.geometry, properties: {} }, { ignoreBoundary: false })) {
        inside.push({ localId: z.id, name: z.name, area: z.metrics?.area ?? Infinity, edge: false });
      }
    }
    inside.sort((a, b) => (a.area ?? 0) - (b.area ?? 0));
    let text;
    if (inside.length) {
      const item = (x) => `<button type="button" class="bag" ${x.dbId ? `data-konum-db="${x.dbId}"` : `data-konum-yerel="${x.localId}"`}>${esc(x.name)}</button>${x.edge ? ' <small>(sınırında)</small>' : ''}`;
      text = inside.length === 1
        ? `Bu yer ${item(inside[0])} içinde.`
        : `Bu yer iç içe ${inside.length}${server.truncated ? '+' : ''} bölgenin içinde, en içteki önce: ${inside.map(item).join(', ')}.`;
      const first = inside[0];
      if (first.dbId) openDb(first.dbId, { focus: false });
      else select(first.localId);
    } else {
      let nearest = null;
      for (const z of zones.values()) {
        const rings = z.geometry.type === 'Polygon' ? z.geometry.coordinates : z.geometry.coordinates.flat();
        for (const ring of rings) {
          const d = turf.distance(pt, turf.nearestPointOnLine(turf.lineString(ring), pt), { units: 'kilometers' }) * 1000;
          if (!nearest || d < nearest.d) nearest = { z, d };
        }
      }
      if (failed) text = `Bölgeler sorulamadı: ${esc(failed.message)}`;
      else if (nearest) text = `Hiçbir bölgenin içinde değil. Haritadakiler arasında en yakını <b>${esc(nearest.z.name)}</b>, ${esc(fmtLength(nearest.d))} uzakta.`;
      else text = 'Hiçbir bölgenin içinde değil.';
    }
    box.classList.toggle('icinde', inside.length > 0);
    box.innerHTML = head + text + close;
  }

  /** Haritadaki bir noktayı sorar: işaret koyar ve içeren bölgeleri gösterir. */
  function askPoint(latlng, name) {
    const ll = L.latLng(latlng.lat, ((((latlng.lng + 180) % 360) + 360) % 360) - 180); // sonsuz kayan haritada boylamı sar
    pin.setLatLng(latlng).addTo(map);
    showLocation({ name: name || `${num(ll.lat, 5)}, ${num(ll.lng, 5)}`, lat: ll.lat, lng: ll.lng });
  }
  map.on('contextmenu', (e) => {
    if (drawer) return;
    askPoint(e.latlng, 'Seçilen nokta');
  });

  $('#konum').addEventListener('click', (e) => {
    const db = Number(e.target.closest('[data-konum-db]')?.dataset.konumDb);
    if (db) return void openDb(db);
    const local = e.target.closest('[data-konum-yerel]')?.dataset.konumYerel;
    if (local && zones.has(local)) return select(local, { focus: true });
    if (e.target.closest('.kapat')) {
      $('#konum').hidden = true;
      pin.remove();
    }
  });

  // ---------- Geri al / yinele ----------
  // Komut yığını. Her komut "önce" ve "sonra" durumunu taşır; geri alma öncekini, yineleme sonrakini uygular ve
  // sunucuya her zamanki kayıt yoluyla yazar (çakışma denetimi dahil). Komutlar sırayla çalışır.
  // Kapsam: çizim, silme, köşe düzenlemesi, ad, renk/dolgu/çizgi. İçe aktarma ve sunucudaki başka değişiklikler dışarıda.
  const undoStack = (() => {
    const LIMIT = 100;
    const MERGE_MS = 1500;
    const undo = [];
    const redo = [];
    let replaying = false;
    let queue = Promise.resolve();
    let flashTimer;
    const flash = (t) => {
      if (drawer) return; // çizim ipucunun üstüne yazma
      hint(t);
      clearTimeout(flashTimer);
      flashTimer = setTimeout(() => !drawer && hint(''), 2500);
    };
    const buttons = { geri: $('[data-gecmis="geri"]'), ileri: $('[data-gecmis="ileri"]') };

    function render() {
      const u = undo.at(-1);
      const r = redo.at(-1);
      buttons.geri.disabled = !u;
      buttons.ileri.disabled = !r;
      const t1 = u ? `Geri al: ${u.label} (Ctrl+Z)` : 'Geri al (Ctrl+Z)';
      const t2 = r ? `Yinele: ${r.label} (Ctrl+Shift+Z)` : 'Yinele (Ctrl+Shift+Z)';
      buttons.geri.title = t1;
      buttons.geri.setAttribute('aria-label', t1);
      buttons.ileri.title = t2;
      buttons.ileri.setAttribute('aria-label', t2);
    }

    function record(cmd) {
      if (replaying) return;
      const last = undo.at(-1);
      const now = performance.now();
      if (cmd.merge && last && last.merge === cmd.merge && last.ref === cmd.ref && now - last.at < MERGE_MS) {
        last.after = cmd.after;
        last.at = now;
      } else {
        undo.push({ ...cmd, at: now });
        if (undo.length > LIMIT) undo.shift();
      }
      redo.length = 0;
      render();
    }

    /** Tutamağın bugünkü bölgesi: haritadaysa o, değilse sunucudan açılır. */
    async function live(ref) {
      const z = zones.get(ref.id);
      if (z) return z;
      if (ref.dbId) {
        const opened = await openDb(ref.dbId, { focus: false });
        if (opened) return opened;
      }
      return null;
    }

    async function recreate(ref, snap) {
      const layer = layerFromGeometry(snap.geometry);
      if (!layer) return null;
      if (ref.dbId) refsByDb.delete(ref.dbId);
      ref.dbId = null;
      const z = addZone({ layer, name: snap.name, style: clone(snap.style), ref, shape: snap.shape ?? null, meta: snap.shape ? {} : undefined });
      select(z.id);
      await save(z.id);
      return z;
    }

    function setStyle(z, style) {
      z.style = clone(style);
      applyStyle(z);
      renderSelected();
      scheduleSave(z.id, 0);
      loadList();
    }

    function setName(z, name) {
      z.name = name;
      z.layer.setTooltipContent(esc(name));
      if (z.id === selectedId) nameInput.value = name;
      scheduleSave(z.id, 0);
    }

    /** Komutu bir yöne uygular; bölge bulunamazsa false. */
    async function apply(cmd, back) {
      if ((cmd.kind === 'ciz' && back) || (cmd.kind === 'sil' && !back)) {
        const z = await live(cmd.ref);
        if (!z) return !cmd.ref.dbId; // hiç kaydedilmemiş ve artık yoksa zaten istenen durumdayız
        return deleteZone(z.id, { record: false, quiet: true });
      }
      if (cmd.kind === 'ciz' || cmd.kind === 'sil') return !!(await recreate(cmd.ref, cmd.snapshot));
      const z = await live(cmd.ref);
      if (!z) return false;
      const value = back ? cmd.before : cmd.after;
      if (cmd.kind === 'geometri') {
        restoreGeometry(z, value, 'shapeAfter' in cmd ? (back ? cmd.shapeBefore : cmd.shapeAfter) : undefined);
        if (overlapFor === z.id) clearOverlaps();
        if (z.conflict) hideConflict(z);
        scheduleSave(z.id, 0);
      } else if (cmd.kind === 'stil') setStyle(z, value);
      else if (cmd.kind === 'ad') setName(z, value);
      if (z.id !== selectedId) select(z.id);
      if (!map.getBounds().intersects(z.layer.getBounds())) map.fitBounds(z.layer.getBounds(), { padding: [60, 60], maxZoom: 17, animate: !reduceMotion });
      return true;
    }

    function step(back) {
      queue = queue.then(async () => {
        const from = back ? undo : redo;
        const to = back ? redo : undo;
        const cmd = from.pop();
        if (!cmd) return;
        render();
        replaying = true;
        let ok = false;
        try {
          ok = await apply(cmd, back);
        } catch (err) {
          toast(`${back ? 'Geri alınamadı' : 'Yinelenemedi'}: ${err.message}`, { hata: true });
        } finally {
          replaying = false;
        }
        if (ok) {
          to.push(cmd);
          flash(`${back ? 'Geri alındı' : 'Yinelendi'}: ${cmd.label}`);
        } else {
          toast(`${cmd.label}: bölge artık yok, bu adım atlandı.`);
        }
        render();
      });
      return queue;
    }

    buttons.geri.addEventListener('click', () => step(true));
    buttons.ileri.addEventListener('click', () => step(false));
    render();
    return { record, undo: () => step(true), redo: () => step(false), get sizes() { return [undo.length, redo.length]; } };
  })();

  // ---------- Hesap ----------
  // Giriş, kayıt, çıkış. Oturum HttpOnly çerezde; sayfa yalnız kimin girdiğini bilir.
  const hesap = (() => {
    const pencere = $('#hesap');
    const form = $('#hesap-form');
    const ad = $('#hesap-ad');
    const parola = $('#hesap-parola');
    const gonder = $('#hesap-gonder');
    const genelHata = $('#hesap-hata');
    let kip = 'giris';
    let kullanici = null;

    function goster() {
      const etiket = $('#hesap-etiket');
      const dugme = $('#hesap-ac');
      etiket.textContent = kullanici ? kullanici.username : 'Giriş';
      dugme.toggleAttribute('data-icerde', !!kullanici);
      dugme.setAttribute('aria-label', kullanici ? `Hesap: ${kullanici.username}` : 'Giriş yap ya da hesap aç');
      dugme.title = kullanici ? 'Hesap' : 'Giriş yap ya da hesap aç';
    }

    function hata(alan, metin) {
      const el = $(`#hesap-${alan}-hata`);
      const girdi = alan === 'ad' ? ad : parola;
      el.textContent = metin || '';
      el.hidden = !metin;
      if (metin) girdi.setAttribute('aria-invalid', 'true');
      else girdi.removeAttribute('aria-invalid');
    }
    function temizle() {
      hata('ad', '');
      hata('parola', '');
      genelHata.hidden = true;
    }

    function kipSec(yeni) {
      kip = yeni;
      for (const b of pencere.querySelectorAll('[data-kip]')) b.setAttribute('aria-pressed', String(b.dataset.kip === kip));
      const kayit = kip === 'kayit';
      $('#hesap-baslik').textContent = kayit ? 'Hesap aç' : 'Giriş yap';
      gonder.textContent = kayit ? 'Hesap aç' : 'Giriş yap';
      parola.autocomplete = kayit ? 'new-password' : 'current-password';
      $('#hesap-ad-not').hidden = !kayit;
      $('#hesap-parola-not').hidden = !kayit;
      temizle();
    }

    function ac() {
      const icerde = !!kullanici;
      form.hidden = icerde;
      $('#hesap-icerde').hidden = !icerde;
      $('#hesap-cikis-hata').hidden = true;
      if (icerde) {
        $('#hesap-kim').textContent = kullanici.username;
        anahtarlariYukle();
      }
      else {
        parola.value = '';
        $('#hesap-goster').checked = false;
        parola.type = 'password';
        kipSec(kip);
      }
      pencere.showModal();
      (icerde ? pencere.querySelector('#hesap-icerde .ana') : ad).focus();
    }

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      temizle();
      if (!ad.value.trim()) return hata('ad', 'Kullanıcı adını yaz.'), ad.focus();
      if (!parola.value) return hata('parola', 'Parolayı yaz.'), parola.focus();
      gonder.disabled = true;
      try {
        const yol = kip === 'kayit' ? '/api/v1/auth/register' : '/api/v1/auth/login';
        const data = await api(yol, { method: 'POST', body: JSON.stringify({ username: ad.value, password: parola.value }) });
        kullanici = data.user;
        parola.value = '';
        goster();
        girisYapan = kullanici;
        reloadZones(); // artık kendi özel bölgelerin de görünür
        loadList();
        pencere.close();
        toast(kip === 'kayit' ? `Hesabın açıldı. Hoş geldin, ${kullanici.username}.` : `Giriş yaptın: ${kullanici.username}`);
      } catch (err) {
        const d = err.data?.details;
        if (d && !Array.isArray(d) && (d.username || d.password)) {
          hata('ad', d.username);
          hata('parola', d.password);
          (d.username ? ad : parola).focus();
        } else {
          genelHata.textContent = err.status ? err.message : 'Sunucuya ulaşılamadı; bağlantını denetle.';
          genelHata.hidden = false;
          if (err.status === 401) parola.select();
        }
      } finally {
        gonder.disabled = false;
      }
    });

    async function cik(herYerden) {
      try {
        const data = await api('/api/v1/auth/logout', { method: 'POST', body: JSON.stringify({ everywhere: herYerden }) });
        kullanici = null;
        goster();
        girisYapan = null;
        reloadZones(); // özel bölgeler haritadan kalkar
        loadList();
        pencere.close();
        toast(herYerden ? `Bütün cihazlardan çıkıldı (${data.closed_sessions} oturum).` : 'Çıkış yapıldı.');
      } catch (err) {
        const el = $('#hesap-cikis-hata');
        el.textContent = err.status ? err.message : 'Sunucuya ulaşılamadı; bağlantını denetle.';
        el.hidden = false;
      }
    }

    // ---------- API anahtarları ----------
    const tarih = (iso) => new Date(iso).toLocaleDateString('tr-TR', { day: 'numeric', month: 'short', year: 'numeric' });
    function anahtarHata(m) {
      const el = $('#anahtar-hata');
      el.textContent = m || '';
      el.hidden = !m;
    }
    async function anahtarlariYukle() {
      anahtarHata('');
      const liste = $('#anahtar-liste');
      try {
        const d = await api('/api/v1/keys');
        liste.replaceChildren();
        for (const k of d.keys) {
          const li = document.createElement('li');
          const ad = document.createElement('span');
          ad.className = 'ad';
          ad.textContent = k.name;
          const bilgi = document.createElement('span');
          bilgi.className = 'bilgi';
          const kod = document.createElement('code');
          kod.textContent = k.hint;
          const parca = [k.scope === 'read' ? 'yalnız okuma' : 'okuma ve yazma', `${tarih(k.created_at)} üretildi`, k.last_used_at ? `son kullanım ${tarih(k.last_used_at)}` : 'hiç kullanılmadı'];
          if (k.expires_at && !k.expired) parca.push(`${tarih(k.expires_at)} tarihinde biter`);
          bilgi.append(kod, ' · ' + parca.join(' · '));
          if (k.expired) {
            const b = document.createElement('span');
            b.className = 'bitmis';
            b.textContent = ' · süresi doldu';
            bilgi.append(b);
          }
          const sil = document.createElement('button');
          sil.type = 'button';
          sil.textContent = 'Sil';
          sil.setAttribute('aria-label', `${k.name} anahtarını sil`);
          sil.addEventListener('click', async () => {
            if (!confirm(`"${k.name}" anahtarı silinsin mi? Bu anahtarı kullanan betikler hemen erişimini yitirir.`)) return;
            try {
              await api(`/api/v1/keys/${k.id}`, { method: 'DELETE' });
              toast('Anahtar silindi.');
              anahtarlariYukle();
            } catch (err) {
              anahtarHata(err.status ? err.message : 'Sunucuya ulaşılamadı; bağlantını denetle.');
            }
          });
          li.append(ad, sil, bilgi);
          liste.append(li);
        }
        $('#anahtar-bos').hidden = d.keys.length > 0;
        $('#anahtar-uret').disabled = d.keys.length >= d.limit;
        $('#anahtar-uret').title = d.keys.length >= d.limit ? `En çok ${d.limit} anahtar olabilir.` : '';
      } catch (err) {
        anahtarHata(err.status ? err.message : 'Anahtarlar yüklenemedi; bağlantını denetle.');
      }
    }
    $('#anahtar-uret').addEventListener('click', async () => {
      anahtarHata('');
      const sure = $('#anahtar-sure').value;
      const b = $('#anahtar-uret');
      b.disabled = true;
      try {
        const d = await api('/api/v1/keys', {
          method: 'POST',
          body: JSON.stringify({ name: $('#anahtar-ad').value.trim() || 'Anahtar', scope: $('#anahtar-kapsam').value, days: sure === '' ? null : Number(sure) }),
        });
        $('#anahtar-deger').value = d.key;
        $('#anahtar-yeni-sonuc').hidden = false;
        $('#anahtar-ad').value = '';
        $('#anahtar-deger').select();
        await anahtarlariYukle();
      } catch (err) {
        anahtarHata(err.status ? err.message : 'Sunucuya ulaşılamadı; bağlantını denetle.');
      } finally {
        if (!$('#anahtar-uret').title) b.disabled = false;
      }
    });
    $('#anahtar-kopyala').addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText($('#anahtar-deger').value);
        toast('Anahtar kopyalandı.');
      } catch {
        $('#anahtar-deger').select();
        toast('Kopyalanamadı; anahtar seçili, elle kopyalayabilirsin.');
      }
    });
    // Pencere kapanınca gösterilen anahtar silinir: bir daha görünmesin.
    pencere.addEventListener('close', () => {
      $('#anahtar-deger').value = '';
      $('#anahtar-yeni-sonuc').hidden = true;
    });

    $('#hesap-ac').addEventListener('click', ac);
    for (const b of pencere.querySelectorAll('[data-kip]')) b.addEventListener('click', () => { kipSec(b.dataset.kip); ad.focus(); });
    for (const b of pencere.querySelectorAll('[data-kapat]')) b.addEventListener('click', () => pencere.close());
    $('#hesap-goster').addEventListener('change', (e) => (parola.type = e.target.checked ? 'text' : 'password'));
    $('#hesap-cikis').addEventListener('click', () => cik(false));
    $('#hesap-her-yerden').addEventListener('click', () => cik(true));
    ad.addEventListener('input', () => hata('ad', ''));
    parola.addEventListener('input', () => hata('parola', ''));
    pencere.addEventListener('close', () => (parola.value = ''));

    api('/api/v1/auth/me').then((d) => { kullanici = girisYapan = d.user; goster(); const z = zones.get(selectedId); if (z) renderSelected(); }).catch(() => {});
    return { get kullanici() { return kullanici; } };
  })();

  // ---------- Yardım ve klavye ----------
  $('#yardim-ac').addEventListener('click', () => $('#yardim').showModal());

  document.addEventListener('keydown', (e) => {
    // Ctrl+Z / Ctrl+Shift+Z / Ctrl+Y (macOS'ta Cmd). Yazı alanında tarayıcının kendi geri alması çalışsın.
    const mod = (e.ctrlKey || e.metaKey) && !e.altKey;
    const k = e.key.toLowerCase();
    if (mod && (k === 'z' || k === 'y') && !e.target.closest('input, select, textarea, dialog')) {
      e.preventDefault();
      const back = k === 'z' && !e.shiftKey;
      if (olcum.aktif && back) olcumGeriAl();
      else if (drawer && back && drawer.deleteLastVertex && drawer._markers?.length) drawer.deleteLastVertex();
      else if (!drawer) back ? undoStack.undo() : undoStack.redo();
      return;
    }
    if (e.target.closest('input, select, textarea, dialog') || e.ctrlKey || e.metaKey || e.altKey) {
      if (e.key === 'Escape' && !results.hidden) results.hidden = true;
      return;
    }
    const key = e.key.toLowerCase();
    // Klavyeyle çizim: odak haritadayken (ya da hiçbir yerde değilken) Boşluk, Enter ve Backspace nişangâhla çalışır.
    const haritada = e.target === haritaEl || e.target === document.body;
    if (haritada && (drawer || olcum.aktif) && e.key === ' ') {
      e.preventDefault();
      return noktaKoy();
    }
    if (haritada && drawer && (e.key === 'Enter' || e.key === 'Backspace')) {
      e.preventDefault();
      return e.key === 'Enter' ? cizimBitir() : sonNoktaSil();
    }
    if (olcum.aktif && (e.key === 'Enter' || e.key === 'Backspace')) {
      e.preventDefault();
      return e.key === 'Enter' ? olcumBitir() : olcumGeriAl();
    }
    if (key === 'm') return olcum.aktif ? olcumBitir() : olcumBaslat(true);
    if (key === 'p') startDraw('cokgen', true);
    else if (key === 'r') startDraw('dikdortgen', true);
    else if (key === 'c') startDraw('daire', true);
    else if (key === 'k') startDraw('koridor', true);
    else if (key === 'b' && selectedId) {
      e.preventDefault();
      $('#tampon-m').focus();
      $('#tampon-m').select();
      tamponOnizle();
    }
    else if (key === 'f') fitAll();
    else if (key === 'i') fileInput.click();
    else if (key === 'e') openExport();
    else if (key === 'n') askPoint(map.getCenter(), 'Haritanın ortası');
    else if (key === 'x' && selectedId) findOverlaps();
    else if ((e.key === 'Delete' || e.key === 'Backspace') && selectedId) {
      e.preventDefault();
      askDelete(selectedId);
    } else if (e.key === 'Escape') {
      if (drawer) stopDraw();
      else if (olcum.aktif || olcum.noktalar.length) olcumKapat();
      else if (selectedId) select(null);
      else $('#konum').hidden = true;
    }
  });

  // ---------- Başlangıç ----------
  refreshFrame();
  loadZones();
  loadList();
})();
