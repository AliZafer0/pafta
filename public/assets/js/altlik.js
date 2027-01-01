/* Pafta · harita altlığı: sokak haritası, topoğrafya ya da uydu görüntüsü.
 * Ana sayfa ve paylaşım sayfası aynı listeyi kullanır. Kaynaklar ücretsiz ve anahtarsızdır; her birinin atfı
 * kendi katmanıyla birlikte görünür. Yeni bir kaynak eklenirse adresi Content-Security-Policy'deki img-src'ye
 * de yazılmalıdır (README, "Kurulum"); tests/AltlikTest.php ikisinin uyumunu denetler.
 */
'use strict';

window.PaftaAltlik = (() => {
  const OSM = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> katkıcıları';

  /** Sıra, seçicideki sıradır. Anahtar, tarayıcıda saklanan değerdir. */
  const ALTLIKLAR = Object.freeze({
    harita: Object.freeze({
      ad: 'Harita',
      aciklama: 'OpenStreetMap sokak haritası',
      adres: 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
      secenek: { maxZoom: 19, attribution: OSM },
    }),
    topo: Object.freeze({
      ad: 'Topoğrafya',
      aciklama: 'OpenTopoMap: eş yükselti eğrileri ve tepe gölgelemesi',
      adres: 'https://tile.opentopomap.org/{z}/{x}/{y}.png',
      // OpenTopoMap 17. düzeyden sonra karo üretmez; daha yakında Leaflet 17'yi büyütür.
      secenek: {
        maxZoom: 19,
        maxNativeZoom: 17,
        attribution: `${OSM}, SRTM · Görünüm &copy; <a href="https://opentopomap.org">OpenTopoMap</a> (<a href="https://creativecommons.org/licenses/by-sa/3.0/deed.tr">CC BY-SA</a>)`,
      },
    }),
    uydu: Object.freeze({
      ad: 'Uydu',
      aciklama: 'Sentinel-2 cloudless 2016 uydu mozaiği (10 m çözünürlük)',
      // EOX'un 2016 katmanı CC BY 4.0'dır (sonraki yıllar ticari olmayan kullanım içindir).
      adres: 'https://tiles.maps.eox.at/wmts/1.0.0/s2cloudless_3857/default/g/{z}/{y}/{x}.jpg',
      secenek: {
        maxZoom: 19,
        maxNativeZoom: 15,
        attribution: '<a href="https://s2maps.eu">Sentinel-2 cloudless</a>, EOX IT Services GmbH (Copernicus Sentinel 2016 verisi değiştirilerek, <a href="https://creativecommons.org/licenses/by/4.0/deed.tr">CC BY 4.0</a>)',
      },
    }),
  });
  const VARSAYILAN = 'harita';
  const ANAHTAR = 'pafta:altlik';

  /** Saklanan değer güvenilmez: yalnız listedeki anahtarlar kabul edilir. */
  const gecerli = (k) => (typeof k === 'string' && Object.prototype.hasOwnProperty.call(ALTLIKLAR, k) ? k : VARSAYILAN);
  function okunan() {
    try { return gecerli(localStorage.getItem(ANAHTAR)); } catch { return VARSAYILAN; }
  }
  function sakla(k) {
    try { localStorage.setItem(ANAHTAR, k); } catch { /* özel kip: bu oturumda kalır */ }
  }

  /**
   * Altlığı haritaya koyar ve isteğe bağlı seçiciyi ekler.
   * @param {L.Map} map
   * @param {{secici?: boolean, konum?: string, katman?: object}} [ayar] katman: her karo katmanına eklenecek Leaflet seçenekleri
   */
  function kur(map, ayar = {}) {
    const katmanlar = {};
    const katman = (k) => {
      if (!katmanlar[k]) {
        const a = ALTLIKLAR[k];
        katmanlar[k] = L.tileLayer(a.adres, { ...a.secenek, ...(ayar.katman || {}) });
      }
      return katmanlar[k];
    };
    let etkin = okunan();
    let kutu = null;
    katman(etkin).addTo(map);
    map.getContainer().dataset.altlik = etkin;

    function sec(k) {
      k = gecerli(k);
      if (k === etkin) return;
      const yeni = katman(k);
      // Yenisi alta girip karoları gelirken eskisi üstte kalmasın diye eskisi hemen kaldırılır;
      // aynı anda iki altlık yüklenmez.
      map.removeLayer(katmanlar[etkin]);
      yeni.addTo(map);
      yeni.bringToBack();
      etkin = k;
      map.getContainer().dataset.altlik = k;
      sakla(k);
      kutu?.querySelectorAll('input').forEach((i) => { i.checked = i.value === k; });
    }

    if (ayar.secici !== false) {
      const Denetim = L.Control.extend({
        options: { position: ayar.konum || 'topright' },
        onAdd() {
          kutu = L.DomUtil.create('fieldset', 'altlik-secici');
          const baslik = L.DomUtil.create('legend', '', kutu);
          baslik.textContent = 'Altlık';
          for (const [k, a] of Object.entries(ALTLIKLAR)) {
            const etiket = L.DomUtil.create('label', '', kutu);
            etiket.title = a.aciklama;
            const girdi = L.DomUtil.create('input', '', etiket);
            girdi.type = 'radio';
            girdi.name = 'altlik';
            girdi.value = k;
            girdi.checked = k === etkin;
            const yazi = L.DomUtil.create('span', '', etiket);
            yazi.textContent = a.ad;
            L.DomEvent.on(girdi, 'change', () => { if (girdi.checked) sec(k); });
          }
          // Seçiciye tıklamak ya da üstünde tekerlek çevirmek haritayı oynatmasın.
          L.DomEvent.disableClickPropagation(kutu);
          L.DomEvent.disableScrollPropagation(kutu);
          return kutu;
        },
      });
      new Denetim().addTo(map);
    }
    return { sec, etkin: () => etkin };
  }

  return Object.freeze({ ALTLIKLAR, VARSAYILAN, gecerli, kur });
})();
