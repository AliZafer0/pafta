// Bağımlılıksız başsız Chromium sürücüsü (Chrome DevTools Protocol). Node 22+ (yerleşik WebSocket).
//
// Tarayıcı: CHROME_BIN ortam değişkeni, yoksa PATH'teki chromium / google-chrome.
// Kök kullanıcıyla yerelde çalıştırırken CHROME_NO_SANDBOX=1 gerekebilir (CI'da gerekmez).
//
// Her sayfa şunları toplar: yakalanmamış istisnalar, console.error, tarayıcı günlüğündeki hatalar (CSP ihlali dahil),
// başarısız ağ istekleri (4xx/5xx ya da bağlantı hatası). Test sonunda bunlar boş olmalı.
import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const bekle = (ms) => new Promise((r) => setTimeout(r, ms));

function tarayiciBul() {
  if (process.env.CHROME_BIN) return process.env.CHROME_BIN;
  for (const ad of ['chromium', 'chromium-browser', 'google-chrome', 'google-chrome-stable']) {
    try {
      return execFileSync('sh', ['-c', `command -v ${ad}`], { encoding: 'utf8' }).trim();
    } catch {}
  }
  throw new Error('Chromium bulunamadı: CHROME_BIN ortam değişkenini ver.');
}

/** @param {{ ekArg?: string[] }} [secenek] ekArg: ek Chromium bayrakları (ör. WebGL'i kapatmak için --disable-3d-apis) */
export async function tarayiciAc({ ekArg = [] } = {}) {
  const profil = mkdtempSync(join(tmpdir(), 'cdp-'));
  const arg = [
    '--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profil}`, '--no-first-run', '--no-default-browser-check',
    '--disable-gpu', '--disable-extensions', '--disable-background-networking', '--disable-component-update', '--mute-audio',
    '--disable-dev-shm-usage', ...ekArg, 'about:blank',
  ];
  if (process.env.CHROME_NO_SANDBOX === '1') arg.unshift('--no-sandbox');
  const surec = spawn(tarayiciBul(), arg, { stdio: 'ignore' });
  const dosya = join(profil, 'DevToolsActivePort');
  for (let i = 0; i < 150 && !existsSync(dosya); i++) await bekle(100);
  if (!existsSync(dosya)) throw new Error('Chromium açılmadı.');
  const port = readFileSync(dosya, 'utf8').split('\n')[0];
  const acik = new Set();
  return {
    port,
    async sayfa(secenek) {
      const s = await sayfaAc(port, secenek);
      acik.add(s);
      const kapat = s.kapat;
      s.kapat = async () => {
        acik.delete(s);
        await kapat();
      };
      return s;
    },
    /** Test başarısız olup kapatılmadan kalan sekmeleri kapatır (sonraki testi etkilemesin). */
    async acikSayfalariKapat() {
      for (const s of [...acik]) await s.kapat().catch(() => {});
    },
    async kapat() {
      surec.kill('SIGTERM');
      await new Promise((r) => (surec.exitCode !== null ? r() : surec.once('exit', r)));
      // Chrome'un yardımcı süreçleri (crashpad vb.) ana süreçten sonra da profile kısa süre yazabilir:
      // silme birkaç kez denenir, yine olmazsa geçici klasör kalır ama test sonucu bozulmaz
      try {
        rmSync(profil, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 });
      } catch (e) {
        console.warn(`geçici profil silinemedi (${profil}): ${e.code || e}`);
      }
    },
  };
}

async function sayfaAc(port, { genislik = 1280, yukseklik = 800, mobil = false, olcek = 1 } = {}) {
  const hedef = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
  const ws = new WebSocket(hedef.webSocketDebuggerUrl);
  await new Promise((r, j) => {
    ws.addEventListener('open', r, { once: true });
    ws.addEventListener('error', j, { once: true });
  });
  let no = 0;
  const bekleyen = new Map();
  const dinleyici = new Map();
  const hatalar = [];
  const istekler = new Map();
  ws.addEventListener('message', (e) => {
    const m = JSON.parse(e.data);
    if (m.id && bekleyen.has(m.id)) {
      const { r, j } = bekleyen.get(m.id);
      bekleyen.delete(m.id);
      return m.error ? j(new Error(`${m.error.message} ${m.error.data || ''}`)) : r(m.result);
    }
    const p = m.params;
    if (m.method === 'Runtime.exceptionThrown') hatalar.push(`istisna: ${p.exceptionDetails.exception?.description || p.exceptionDetails.text}`);
    if (m.method === 'Runtime.consoleAPICalled' && (p.type === 'error' || p.type === 'assert'))
      hatalar.push(`console.${p.type}: ${p.args.map((a) => a.value ?? a.description).join(' ')}`);
    if (m.method === 'Log.entryAdded' && p.entry.level === 'error') hatalar.push(`${p.entry.source}: ${p.entry.text} ${p.entry.url || ''}`.trim());
    if (m.method === 'Network.requestWillBeSent') istekler.set(p.requestId, p.request.url);
    if (m.method === 'Network.responseReceived' && p.response.status >= 400) hatalar.push(`http ${p.response.status}: ${p.response.url}`);
    if (m.method === 'Network.loadingFailed' && !p.canceled && p.blockedReason !== 'inspector')
      hatalar.push(`istek başarısız (${p.errorText}${p.blockedReason ? ', ' + p.blockedReason : ''}): ${istekler.get(p.requestId) || ''}`);
    if (m.method === 'Page.javascriptDialogOpening') {
      // alert/confirm sayfayı kilitler: hata say ve kapat
      hatalar.push(`beklenmeyen ${p.type} penceresi: ${p.message}`);
      ws.send(JSON.stringify({ id: ++no, method: 'Page.handleJavaScriptDialog', params: { accept: false } }));
    }
    for (const f of dinleyici.get(m.method) || []) f(p);
  });
  const c = (method, params = {}, sure = 30000) =>
    new Promise((r, j) => {
      const id = ++no;
      bekleyen.set(id, { r, j });
      ws.send(JSON.stringify({ id, method, params }));
      setTimeout(() => bekleyen.has(id) && (bekleyen.delete(id), j(new Error(`${method} zaman aşımı`))), sure);
    });
  await c('Page.enable');
  await c('Runtime.enable');
  await c('Log.enable');
  await c('Network.enable');
  await c('Emulation.setDeviceMetricsOverride', { width: genislik, height: yukseklik, deviceScaleFactor: olcek, mobile: mobil });
  if (mobil) await c('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 5 });

  const sayfa = {
    c,
    hatalar,
    on(olay, f) {
      dinleyici.set(olay, [...(dinleyici.get(olay) || []), f]);
    },
    /** Sayfada ifade değerlendirir; Promise beklenir, sonuç JSON olarak döner. İstisna fırlatılır. */
    async js(ifade, sure) {
      const r = await c('Runtime.evaluate', { expression: ifade, returnByValue: true, awaitPromise: true }, sure);
      if (r.exceptionDetails) throw new Error(`sayfa: ${r.exceptionDetails.exception?.description || r.exceptionDetails.text}`);
      return r.result.value;
    },
    async git(url, { yuklenme = 'load' } = {}) {
      const bitti = new Promise((r) => dinleyici.set(yuklenme === 'load' ? 'Page.loadEventFired' : 'Page.domContentEventFired', [r]));
      await c('Page.navigate', { url });
      await Promise.race([bitti, bekle(20000)]);
    },
    async bekleKosul(ifade, { sure = 10000, aralik = 50 } = {}) {
      const son = Date.now() + sure;
      while (Date.now() < son) {
        if (await sayfa.js(`!!(${ifade})`)) return true;
        await bekle(aralik);
      }
      throw new Error(`koşul gerçekleşmedi: ${ifade}`);
    },
    async tikla(secici) {
      const k = await sayfa.js(`(() => { const e = document.querySelector(${JSON.stringify(secici)}); if (!e) return null; e.scrollIntoView({ block: 'center' }); const r = e.getBoundingClientRect(); return [r.x + r.width / 2, r.y + r.height / 2]; })()`);
      if (!k) throw new Error(`bulunamadı: ${secici}`);
      await sayfa.fare(k[0], k[1]);
    },
    async fare(x, y, tur = ['mousePressed', 'mouseReleased']) {
      for (const type of tur) await c('Input.dispatchMouseEvent', { type, x, y, button: 'left', clickCount: 1 });
    },
    async dokun(x, y) {
      await c('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
      await c('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    },
    async tus(key, { mod = 0 } = {}) {
      const kodlar = { Enter: 13, Escape: 27, Tab: 9, Backspace: 8, ArrowDown: 40, ArrowUp: 38, ArrowLeft: 37, ArrowRight: 39, ' ': 32, Delete: 46, Home: 36, End: 35, F10: 121 };
      const tek = key.length === 1;
      const code = tek ? (/[a-z]/i.test(key) ? 'Key' + key.toUpperCase() : /\d/.test(key) ? 'Digit' + key : key) : key;
      const vk = tek ? key.toUpperCase().charCodeAt(0) : kodlar[key];
      await c('Input.dispatchKeyEvent', { type: 'keyDown', key, code, windowsVirtualKeyCode: vk, modifiers: mod, text: !mod && tek ? key : key === 'Enter' && !mod ? '\r' : undefined });
      await c('Input.dispatchKeyEvent', { type: 'keyUp', key, code, windowsVirtualKeyCode: vk, modifiers: mod });
    },
    async yaz(metin) {
      await c('Input.insertText', { text: metin });
    },
    async dosyaSec(secici, dosyalar) {
      const kok = await c('DOM.getDocument', {});
      const { nodeId } = await c('DOM.querySelector', { nodeId: kok.root.nodeId, selector: secici });
      if (!nodeId) throw new Error(`dosya girdisi yok: ${secici}`);
      await c('DOM.setFileInputFiles', { nodeId, files: dosyalar });
    },
    async ekran(dosya) {
      const { data } = await c('Page.captureScreenshot', { format: 'png' });
      const { writeFileSync } = await import('node:fs');
      writeFileSync(dosya, Buffer.from(data, 'base64'));
    },
    /** Yatay taşma (px): 0 olmalı. */
    tasma() {
      return sayfa.js('document.documentElement.scrollWidth - document.documentElement.clientWidth');
    },
    /** axe-core (AXE_JS ortam değişkeni verilmişse): ciddi ve kritik ihlaller. */
    async axe(baglam = 'document') {
      if (!process.env.AXE_JS) return null;
      await sayfa.js(readFileSync(process.env.AXE_JS, 'utf8') + ';1');
      return sayfa.js(
        `axe.run(${baglam}, { resultTypes: ['violations'] }).then((r) => r.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => ({ id: v.id, etki: v.impact, n: v.nodes.length, ornek: v.nodes[0]?.target?.join(' ') })))`,
        60000,
      );
    },
    async kapat() {
      ws.close();
      await fetch(`http://127.0.0.1:${port}/json/close/${hedef.id}`).catch(() => {});
    },
  };
  return sayfa;
}

// ---------- Küçük test çalıştırıcı ----------

const ghKac = (s) => String(s).slice(0, 3000).replace(/%/g, '%25').replace(/\r/g, '%0D').replace(/\n/g, '%0A');

export function calistirici({ sonra } = {}) {
  const sonuclar = [];
  // Testin dışında çöken süreç de (yakalanmamış hata) Actions ek açıklamasında görünsün
  if (process.env.GITHUB_ACTIONS) {
    for (const olay of ['uncaughtException', 'unhandledRejection']) {
      process.on(olay, (e) => {
        const son = sonuclar.at(-1);
        console.log(`::error title=${olay} (son test ${ghKac(son?.ad ?? '-').replace(/[:,]/g, ' ')})::${ghKac(e?.stack || e)}`);
        process.exit(1);
      });
    }
  }
  return {
    async dene(ad, f) {
      const t0 = Date.now();
      try {
        try {
          await f();
        } finally {
          await sonra?.();
        }
        sonuclar.push({ ad, ok: true, ms: Date.now() - t0 });
        console.log(`✔ ${ad} (${Date.now() - t0} ms)`);
      } catch (e) {
        sonuclar.push({ ad, ok: false, hata: String(e?.stack || e) });
        console.log(`✖ ${ad}\n    ${String(e?.message || e).split('\n').join('\n    ')}`);
        // GitHub Actions: iş günlüğü oturumsuz okunamaz, ek açıklamalar okunur
        if (process.env.GITHUB_ACTIONS) {
          console.log(`::error title=${ghKac(ad).replace(/[:,]/g, ' ')}::${ghKac(e?.message || e)}`);
        }
      }
    },
    ozet() {
      const k = sonuclar.filter((s) => !s.ok).length;
      console.log(`\n${sonuclar.length - k}/${sonuclar.length} gerçek tarayıcı testi geçti.`);
      if (process.env.GITHUB_ACTIONS) console.log(`::notice title=Tarayıcı testleri::${sonuclar.length - k}/${sonuclar.length} geçti${k ? ghKac(`; başarısız: ${sonuclar.filter((s) => !s.ok).map((s) => s.ad).join(' | ')}`) : ''}`);
      return { sonuclar, basarisiz: k };
    },
  };
}

export function esit(a, b, mesaj = '') {
  if (JSON.stringify(a) !== JSON.stringify(b)) throw new Error(`${mesaj} beklenen ${JSON.stringify(b)}, gelen ${JSON.stringify(a)}`);
}
export function dogru(v, mesaj = 'koşul yanlış') {
  if (!v) throw new Error(mesaj);
}
