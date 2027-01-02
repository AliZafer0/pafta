# Leaflet.draw: bakım durumu ve seçenekler

Durum: 2027-01-02. Bu belge bir karar önerisidir; kütüphane değiştirilmedi.

## Bugün

- `leaflet-draw` 1.0.4, npm'deki son sürüm, **24.10.2018**. Altı yılı aşkın süredir yeni sürüm yok.
- Güvenlik ilanı yok (OSV, 2027-01-02). Kütüphane yalnız kullanıcının kendi tarayıcısında çizim yapar, ağ ya da
  HTML girdisi işlemez; saldırı yüzeyi küçüktür.
- Yerel kopya: `public/assets/vendor/leaflet-draw-1.0.4/` (SRI özeti paketle aynı, `tests/SaticiTest.php`).
- Pafta'nın kullandığı yüzey küçük (`public/assets/js/app.js`):
  - çizim: `L.Draw.Polygon` (`allowIntersection: false`), `L.Draw.Rectangle`, `L.Draw.Circle`, `L.Draw.Polyline` (koridor)
  - olaylar: `draw:created`, `draw:drawstop`, `draw:drawvertex`
  - düzenleme: katman başına `layer.editing.enable()/disable()` (köşe tutamaçları, daire yarıçapı)
  - araç çubuğu Leaflet.draw'ın değil Pafta'nın; Leaflet.draw'ın kendi denetimi kullanılmıyor.
- Bilinen sorun ve geçici çözüm: dikdörtgen ve daire çizerken belgedeki her `touchstart` engelleniyor; dokunmatik
  ekranda çizim eylem çubuğu bunun için ayrı ele alınıyor (`app.js`, "Leaflet.draw dikdörtgen ve daire çizerken…").
  Çokgen çizerken kesişme engeli yalnız son eklenen kenara bakıyor; sunucu artık bütün geometriyi denetliyor
  (`Geo\Validity`), bu nedenle arayüzden geçen geçersiz bir çokgen kaydedilmez.

## Seçenekler

| Seçenek | Sürüm / tarih (npm) | Lisans | Artı | Eksi |
|---|---|---|---|---|
| **Olduğu gibi kalmak** | leaflet-draw 1.0.4, 2018-10-24 | MIT | Sıfır iş; davranış test altında | Leaflet 2 ile uyum beklenmez; dokunmatik sorunları Pafta'da yamalı |
| **Leaflet-Geoman (free)** | @geoman-io/leaflet-geoman-free 2.20.10, 2026-12-29 | MIT | Etkin bakım; çokgen, dikdörtgen, daire, çizgi, köşe düzenleme, kesişme engeli, dokunmatik; Leaflet ^1.2 | Olay adları ve seçenekler farklı (`pm:create`, `layer.pm.enable()`); araç çubuğu kullanılmadan da sürülebilir. |
| **Terra Draw + Leaflet bağdaştırıcısı** | terra-draw 1.42.1, 2026-12-26; terra-draw-leaflet-adapter 1.4.1 | MIT | Etkin bakım; harita kütüphanesinden bağımsız (ileride MapLibre'ye geçişi kolaylaştırır); doğrulama kancaları | Leaflet katmanları yerine kendi GeoJSON deposu: Pafta'nın katman modeli (seçim, stil, geri al) yeniden bağlanmalı; en büyük iş |
| **Leaflet.Editable** | leaflet-editable 1.3.2, 2025-07-28 | WTFPL | Küçük, yalnız düzenleme ve çizim API'si | Daire/dikdörtgen kısıtlı; lisans alışılmadık (kurumsal kullanımda soru çıkarabilir) |
| **Çatal (fork)** | — | MIT | Yalnız gereken düzeltmeler | Bakım Pafta'ya kalır |

## Öneri

1. **Şimdilik kalmak.** Güvenlik açığı yok, yüzey küçük, sunucu doğrulaması eksik kalan yeri kapatıyor.
2. **Leaflet 2 yayımlandığında ya da dokunmatik sorun büyüdüğünde Leaflet-Geoman'a geçmek.** En yakın API ve aynı
   katman modeli. Tahmini iş: `app.js`'de çizim başlatma (~4 yer), üç olay, katman düzenleme (~3 yer) ve dokunmatik
   geçici çözümünün kaldırılması. Geçişi `tests/tarayici/calistir.mjs` içindeki çizim testi güvenceye alır; önce bu
   test Geoman'la geçmeli.
3. Harita kütüphanesinden bağımsızlık bir hedef olursa Terra Draw değerlendirilmeli; Pafta'nın katman modelinin
   yeniden yazılmasını gerektirdiği için ayrı bir iş olarak planlanmalı.
