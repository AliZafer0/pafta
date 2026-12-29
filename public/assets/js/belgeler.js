// API belgesi sayfası: örnek sekmeleri, kopyalama ve GET uçları için "Dene".
// Yanıtlar yalnız textContent ile yazılır; sayfaya HTML olarak hiçbir şey girmez.
(() => {
  'use strict';

  const SINIR = 20000; // gösterilecek en çok karakter

  // ---- içindekiler: dar ekranda kapalı başlar, bir işleme gidince kapanır
  const icindekiler = document.querySelector('[data-icindekiler]');
  const dar = window.matchMedia('(max-width: 900px)');
  if (icindekiler) {
    if (dar.matches) icindekiler.open = false;
    icindekiler.addEventListener('click', (e) => {
      if (dar.matches && e.target.closest('a')) icindekiler.open = false;
    });
    dar.addEventListener('change', () => { if (!dar.matches) icindekiler.open = true; });
  }

  // ---- sekmeler (curl / fetch): ok tuşlarıyla gezilir
  for (const kap of document.querySelectorAll('[data-ornek]')) {
    const sekmeler = [...kap.querySelectorAll('[role="tab"]')];
    const sec = (s, odakla) => {
      for (const t of sekmeler) {
        const secili = t === s;
        t.setAttribute('aria-selected', String(secili));
        t.tabIndex = secili ? 0 : -1;
        document.getElementById(t.getAttribute('aria-controls')).hidden = !secili;
      }
      if (odakla) s.focus();
    };
    for (const [n, t] of sekmeler.entries()) {
      t.addEventListener('click', () => sec(t, false));
      t.addEventListener('keydown', (e) => {
        const yon = { ArrowRight: 1, ArrowLeft: -1, Home: -n, End: sekmeler.length - 1 - n }[e.key];
        if (yon === undefined) return;
        e.preventDefault();
        sec(sekmeler[(n + yon + sekmeler.length) % sekmeler.length], true);
      });
    }
  }

  // ---- kopyala
  if (navigator.clipboard && window.isSecureContext) {
    for (const d of document.querySelectorAll('.kopyala')) {
      d.hidden = false;
      d.addEventListener('click', async () => {
        const metin = d.parentElement.querySelector('code').textContent;
        try {
          await navigator.clipboard.writeText(metin);
          d.textContent = 'Kopyalandı';
        } catch {
          d.textContent = 'Kopyalanamadı';
        }
        setTimeout(() => { d.textContent = 'Kopyala'; }, 1600);
      });
    }
  }

  // ---- dene (yalnız GET, yalnız bu sitenin /api/ yolları)
  for (const form of document.querySelectorAll('form[data-dene]')) {
    const sablon = form.dataset.yol;
    if (!sablon.startsWith('/api/')) continue;
    form.hidden = false;
    const sonuc = form.querySelector('.sonuc');
    const durum = sonuc.querySelector('.durum');
    const govde = sonuc.querySelector('code');
    const dugme = form.querySelector('.gonder');

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      let yol = sablon;
      const sorgu = new URLSearchParams();
      for (const girdi of form.querySelectorAll('input[name]')) {
        const v = girdi.value.trim();
        if (girdi.dataset.yer === 'path') {
          if (!v) {
            girdi.focus();
            return;
          }
          yol = yol.replace('{' + girdi.name + '}', encodeURIComponent(v));
        } else if (v) {
          sorgu.set(girdi.name, v);
        }
      }
      const adres = yol + (sorgu.size ? '?' + sorgu : '');
      dugme.disabled = true;
      sonuc.hidden = false;
      durum.textContent = 'İstek gidiyor…';
      govde.textContent = '';
      const bas = performance.now();
      try {
        const y = await fetch(adres, { method: 'GET', credentials: 'same-origin', headers: { Accept: 'application/json' }, redirect: 'error' });
        const ms = Math.round(performance.now() - bas);
        const kalan = y.headers.get('RateLimit-Remaining');
        const kimlik = y.headers.get('X-Request-Id');
        durum.textContent = `${y.status}${y.statusText ? ' ' + y.statusText : ''} · ${ms} ms` +
          (kalan !== null ? ` · kalan istek ${kalan}` : '') + (kimlik ? ` · X-Request-Id ${kimlik}` : '');
        durum.className = 'durum ' + (y.ok ? 'iyi' : 'kotu');
        let metin = await y.text();
        if ((y.headers.get('Content-Type') || '').includes('json')) {
          try { metin = JSON.stringify(JSON.parse(metin), null, 2); } catch { /* olduğu gibi */ }
        }
        govde.textContent = metin.length > SINIR ? metin.slice(0, SINIR) + `\n… (${metin.length - SINIR} karakter daha)` : metin;
      } catch {
        durum.textContent = 'İstek gönderilemedi (bağlantı yok ya da yönlendirme).';
        durum.className = 'durum kotu';
      } finally {
        dugme.disabled = false;
      }
    });
  }
})();
