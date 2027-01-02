// Pafta: gerçek tarayıcı testleri (başsız Chromium, CDP). Bağımlılık yok; Node 22+, PHP ve test veritabanı gerekir.
//   PAFTA_TEST_DSN=… PAFTA_TEST_USER=… [PAFTA_TEST_PASS=…] CHROME_BIN=… [AXE_JS=…] [EKRAN_DIZINI=…] node tests/tarayici/calistir.mjs
//
// Uygulama `php -S` ile, önerilen CSP üstbilgisi altında açılır (README). Harita karoları (dış ağ) engellenir; geri kalan
// her istek aynı kökene gitmeli. Konsol hatası, CSP ihlali ve başarısız istek hata sayılır.
import { spawn, spawnSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createServer } from 'node:net';
import { tarayiciAc, calistirici, esit, dogru } from './cdp.mjs';

const KOK = fileURLToPath(new URL('../../', import.meta.url));
const DSN = process.env.PAFTA_TEST_DSN;
if (!DSN) {
  console.log('PAFTA_TEST_DSN verilmedi; tarayıcı testleri atlandı.');
  process.exit(process.env.CI ? 1 : 0);
}
const PHP = process.env.PHP_BIN || 'php';
const EKRAN = process.env.EKRAN_DIZINI;
if (EKRAN) mkdirSync(EKRAN, { recursive: true });
const CSP = /Content-Security-Policy "([^"]+)"/.exec(readFileSync(join(KOK, 'README.md'), 'utf8'))[1];
const bekle = (ms) => new Promise((r) => setTimeout(r, ms));

// testler arasında: bölgeleri ve hız sınırı sayaçlarını sıfırla (entegrasyon testleri gibi)
function sifirla() {
  sql('DELETE FROM zones');
  rmSync(join(gecici, 'cache', 'rl'), { recursive: true, force: true });
}
function sql(komut) {
  const r = spawnSync(PHP, ['-r', `$p = new PDO(getenv('PAFTA_TEST_DSN'), (string) getenv('PAFTA_TEST_USER'), (string) getenv('PAFTA_TEST_PASS')); $p->exec(${JSON.stringify(komut).replace(/\$/g, '\\$')});`], { encoding: 'utf8' });
  if (r.status !== 0) throw new Error(`sql: ${r.stderr || r.stdout}`);
}
const bosPort = () => new Promise((r) => { const s = createServer().listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => r(p)); }); });

// php -S önünde CSP ekleyen küçük yönlendirici: index.php'yi çağırmadan önce üstbilgi yazar.
const gecici = mkdtempSync(join(tmpdir(), 'pafta-t-'));
const yonlendirici = join(gecici, 'router.php');
writeFileSync(yonlendirici, `<?php
header(${JSON.stringify('Content-Security-Policy: ' + CSP)});
header('Referrer-Policy: strict-origin-when-cross-origin');
$yol = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_file(${JSON.stringify(join(KOK, 'public'))} . $yol)) return false;
require ${JSON.stringify(join(KOK, 'public/index.php'))};
`);
const port = await bosPort();
const ADRES = `http://127.0.0.1:${port}`;
const sunucu = spawn(PHP, ['-S', `127.0.0.1:${port}`, '-t', join(KOK, 'public'), yonlendirici], {
  cwd: KOK,
  stdio: 'ignore',
  env: {
    ...process.env, DB_DSN: DSN, DB_USER: process.env.PAFTA_TEST_USER || '', DB_PASS: process.env.PAFTA_TEST_PASS || '',
    CACHE_DIR: join(gecici, 'cache'), MAX_ZONES: '0', RATE_LIMIT_IP: '100000', RATE_LIMIT_ANON: '100000', RATE_LIMIT_USER: '100000',
  },
});
for (let i = 0; i < 100; i++) {
  try { await fetch(ADRES + '/'); break; } catch { await bekle(100); }
}
sifirla();

const tarayici = await tarayiciAc();
const t = calistirici({ sonra: () => tarayici.acikSayfalariKapat() });
const KAROLAR = ['*://tile.openstreetmap.org/*', '*://*.tile.openstreetmap.org/*', '*://tile.opentopomap.org/*', '*://*.tile.opentopomap.org/*', '*://tiles.maps.eox.at/*'];

async function uygulama(secenek = {}) {
  const s = await tarayici.sayfa(secenek);
  await s.c('Network.setBlockedURLs', { urls: KAROLAR });
  const disIstek = [];
  s.on('Network.requestWillBeSent', (p) => {
    const u = new URL(p.request.url);
    if (!['http:', 'https:'].includes(u.protocol) || u.origin === ADRES) return;
    if (!/tile\.openstreetmap|tile\.opentopomap|tiles\.maps\.eox/.test(u.host)) disIstek.push(p.request.url);
  });
  s.disIstek = disIstek;
  await s.git(`${ADRES}/`);
  await s.bekleKosul(`window.L && window.turf && document.querySelector('#harita .leaflet-pane')`);
  await bekle(400);
  return s;
}
const temiz = (s, ad) => {
  esit(s.hatalar, [], `${ad}: konsol/ağ hatası`);
  esit(s.disIstek, [], `${ad}: dış kaynağa istek`);
};

for (const [ad, secenek] of [
  ['masaüstü 1440×900', { genislik: 1440, yukseklik: 900 }],
  ['telefon 390×844', { genislik: 390, yukseklik: 844, mobil: true, olcek: 3 }],
]) {
  await t.dene(`açılış ${ad}: kütüphaneler yerelden, CSP ihlali yok, taşma yok, axe`, async () => {
    const s = await uygulama(secenek);
    const kaynak = await s.js(`[...document.scripts].map((e) => e.src).concat([...document.querySelectorAll('link[rel=stylesheet]')].map((e) => e.href)).filter(Boolean)`);
    for (const k of kaynak) dogru(k.startsWith(ADRES + '/'), `dış kaynak: ${k}`);
    esit(await s.tasma(), 0, 'yatay taşma');
    const ax = await s.axe();
    if (ax) esit(ax, [], 'axe');
    if (EKRAN) await s.ekran(join(EKRAN, `pafta-${secenek.mobil ? 'telefon' : 'masaustu'}.png`));
    temiz(s, ad);
    await s.kapat();
  });
}

await t.dene('coğrafi doğruluk: istemcinin Turf alanı ile sunucunun kaydettiği alan aynı (60 rastgele geometri)', async () => {
  const s = await uygulama();
  const sonuc = await s.js(`(async () => {
    let tohum = 20270102;
    const r = () => ((tohum = (tohum * 1103515245 + 12345) % 2147483648) / 2147483648);
    const cikti = [];
    for (let i = 0; i < 60; i++) {
      const enlem = -70 + r() * 140, boylam = -179 + r() * 358;
      const boyut = 10 ** (-4 + r() * 4); // ~11 m … ~110 km
      const n = 3 + Math.floor(r() * 10);
      const halka = [];
      for (let k = 0; k < n; k++) {
        const a = (k / n) * 2 * Math.PI, y = boyut * (0.6 + 0.4 * r());
        halka.push([+(boylam + y * Math.cos(a)).toFixed(7), +(enlem + y * Math.sin(a)).toFixed(7)]);
      }
      halka.push(halka[0]);
      const delik = i % 3 === 0 ? [[[boylam - boyut / 5, enlem - boyut / 5], [boylam + boyut / 5, enlem - boyut / 5], [boylam, enlem + boyut / 5], [boylam - boyut / 5, enlem - boyut / 5]].map((p) => p.map((v) => +v.toFixed(7)))] : [];
      const geometry = { type: 'Polygon', coordinates: [halka, ...delik] };
      const istemci = turf.area({ type: 'Feature', properties: {}, geometry });
      const y = await fetch('/api/v1/zones', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ name: 'doğruluk ' + i, geometry, area_m2: 1 }) });
      const j = await y.json();
      cikti.push({ i, durum: y.status, istemci, sunucu: j.area_m2, id: j.id });
    }
    return cikti;
  })()`, 120000);
  let enBuyukGoreli = 0;
  for (const x of sonuc) {
    esit(x.durum, 201, `geometri ${x.i}`);
    const fark = Math.abs(x.sunucu - x.istemci);
    dogru(fark <= Math.max(0.006, x.istemci * 1e-9), `geometri ${x.i}: istemci ${x.istemci} sunucu ${x.sunucu}`);
    if (x.istemci > 1) enBuyukGoreli = Math.max(enBuyukGoreli, fark / x.istemci);
  }
  console.log(`    en büyük göreli fark ${enBuyukGoreli.toExponential(2)} (yuvarlama: 0,01 m²)`);
  // rapor tutarlılığı: CSV toplamı = satırların toplamı = API'deki alanların toplamı
  const rapor = await s.js(`fetch('/api/v1/zones/export?format=csv').then(async (y) => ({ toplam: Number(y.headers.get('x-pafta-total-area-m2')), satirlar: (await y.text()).trim().split('\\r\\n').slice(1).map((l) => Number(l.split(',')[3])) }))`);
  const api = sonuc.reduce((a, x) => a + x.sunucu, 0);
  const satir = rapor.satirlar.reduce((a, x) => a + x, 0);
  dogru(Math.abs(rapor.toplam - api) < 0.05 && Math.abs(satir - api) < 0.05, `rapor toplamları tutarsız: başlık ${rapor.toplam}, satırlar ${satir}, API ${api}`);
  temiz(s, 'doğruluk');
  await s.kapat();
  sifirla();
});

await t.dene('çizim: arayüzde çokgen çizilir, kaydedilir; sunucu alanı arayüzdekiyle aynı; kendini kesen çizim kaydedilmez', async () => {
  const s = await uygulama({ genislik: 1280, yukseklik: 800 });
  const merkez = await s.js(`(() => { const r = document.querySelector('#harita').getBoundingClientRect(); return [r.x + r.width / 2, r.y + r.height / 2]; })()`);
  const [x, y] = merkez;
  await s.tikla('[data-arac="cokgen"]');
  await bekle(200);
  for (const [dx, dy] of [[-120, -80], [120, -80], [140, 90], [-100, 100]]) {
    await s.fare(x + dx, y + dy, ['mouseMoved', 'mousePressed', 'mouseReleased']);
    await bekle(150);
  }
  await s.tikla('[data-cizim="bitir"]');
  await s.bekleKosul(`/Kaydedildi/.test(document.querySelector('#kayit-durum')?.textContent || '')`, { sure: 10000 }).catch(async (e) => {
    throw new Error(`${e.message}\n${await s.js(`JSON.stringify({ durum: document.querySelector('#kayit-durum')?.textContent, ipucu: document.querySelector('#ipucu')?.textContent, sayi: document.querySelector('#antet-sayi')?.textContent })`)}\n${s.hatalar.join('\n')}`);
  });
  const ui = await s.js(`document.querySelector('#secili-ozet-alan').textContent || document.querySelector('#antet-alan').textContent`);
  const liste = await s.js(`fetch('/api/v1/zones?with=geometry&limit=10').then((y) => y.json())`);
  const kayit = (liste.items || liste.data || liste)[0] ?? liste.items?.[0];
  dogru(kayit && kayit.area_m2 > 0, `kayıt yok: ${JSON.stringify(liste).slice(0, 200)}`);
  // arayüzün biçimi (app.js fmtArea): <1 ha m², <10 km² ha, üstü km²; iki ondalık
  const m = kayit.area_m2;
  const [deger, birim] = m < 1e4 ? [m, 'm²'] : m < 1e7 ? [m / 1e4, 'ha'] : [m / 1e6, 'km²'];
  const okunan = Number(ui.replace(/\s|[^\d,.-]/g, '').replace(/\./g, '').replace(',', '.'));
  dogru(ui.includes(birim) && Math.abs(okunan - deger) <= 0.006 * Math.max(1, deger / 100), `arayüz ${ui}, sunucu ${m} m²`);
  if (EKRAN) await s.ekran(join(EKRAN, 'pafta-cizim.png'));

  // papyon: Leaflet.draw allowIntersection:false kesen noktayı kabul etmez; sunucu da 422 verir
  await s.tus('Escape');
  const once = (await s.js(`fetch('/api/v1/zones?limit=100').then((y) => y.json())`)).items?.length;
  await s.tikla('[data-arac="cokgen"]');
  await bekle(200);
  // ilk bölgeyle çakışmasın (çakışma ayrı bir akış: 409 ve uyarı)
  for (const [dx, dy] of [[180, -20], [330, 100], [330, -20], [180, 100]]) {
    await s.fare(x + dx, y + dy, ['mouseMoved', 'mousePressed', 'mouseReleased']);
    await bekle(150);
  }
  await s.tikla('[data-cizim="bitir"]').catch(() => {});
  await bekle(2500);
  const sonra = await s.js(`fetch('/api/v1/zones?limit=100&with=geometry').then((y) => y.json())`);
  for (const z of sonra.items || []) dogru(z.area_m2 > 0, 'geçersiz bölge kaydedildi');
  const dogrudan = await s.js(`fetch('/api/v1/zones', { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ name: 'papyon', geometry: { type: 'Polygon', coordinates: [[[30.7, 36.9], [30.71, 36.91], [30.71, 36.9], [30.7, 36.91], [30.7, 36.9]]] } }) }).then(async (y) => [y.status, (await y.json()).details])`);
  esit(dogrudan[0], 422, 'papyon');
  dogru((sonra.items || []).length <= once + 1, 'beklenenden çok kayıt');
  // Leaflet.draw'ın kesişme uyarısı konsola hata yazmaz; sayfa hatasız kalmalı (bilerek gönderilen papyonun 422'si hariç)
  s.hatalar.splice(0, s.hatalar.length, ...s.hatalar.filter((h) => !/ 422|status of 422/.test(h)));
  temiz(s, 'çizim');
  await s.kapat();
  sifirla();
});

await t.dene('D1: dizi biçimli arama parametresi 400, Nominatim\'e gitmez', async () => {
  const s = await uygulama();
  const r = await s.js(`Promise.all(['/api/v1/places?q[]=ankara', '/api/v1/zones?q[]=x'].map((u) => fetch(u).then(async (y) => [y.status, (await y.json()).error])))`);
  esit(r, [[400, 'invalid_parameter'], [400, 'invalid_parameter']]);
  // 400'ler beklenen; ağ hatası listesinden ayıkla
  s.hatalar.splice(0, s.hatalar.length, ...s.hatalar.filter((h) => !/ 400|status of 400/.test(h)));
  temiz(s, 'D1');
  await s.kapat();
});

await t.dene('klavye: Tab odak görünür, P çokgen aracını açar, Esc kapatır', async () => {
  const s = await uygulama();
  await s.tus('Tab');
  const odak = await s.js(`(() => { const e = document.activeElement; const st = getComputedStyle(e); return { ad: e.tagName + (e.id ? '#' + e.id : ''), gorunur: e.matches(':focus-visible') && (st.outlineStyle !== 'none' || st.boxShadow !== 'none') }; })()`);
  dogru(odak.ad !== 'BODY', 'Tab odak taşımadı');
  dogru(odak.gorunur, `odak görünmüyor: ${odak.ad}`);
  await s.js(`document.activeElement.blur(); document.querySelector('#harita').focus(); 1`);
  await s.tus('p');
  await s.bekleKosul(`!document.querySelector('#cizim-eylem').hidden`);
  await s.tus('Escape');
  await s.bekleKosul(`document.querySelector('#cizim-eylem').hidden`);
  temiz(s, 'klavye');
  await s.kapat();
});

await tarayici.kapat();
sunucu.kill('SIGTERM');
rmSync(gecici, { recursive: true, force: true });
const { basarisiz } = t.ozet();
process.exit(basarisiz ? 1 : 0);
