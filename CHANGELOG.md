# Değişiklik günlüğü

Bu dosya [Keep a Changelog](https://keepachangelog.com/tr-TR/1.1.0/) düzenini, sürüm numaraları [Anlamsal Sürümleme](https://semver.org/lang/tr/)'yi izler.

## [Yayımlanmadı]

## [0.1.0] - 2026-12-07

İlk sürüm. Daha önceki ExeGeo örnek projesinin baştan yazılmış hali.

### Eklendi

- Haritada çokgen ve dikdörtgen çizimi (Leaflet.draw); seçili bölge taranır, köşe tutamaçlarıyla düzenlenir.
- Çizer çizmez alan, çevre uzunluğu ve merkez hesabı (Turf.js).
- Bölge stili: dolgu ve çizgi rengi, saydamlık, kalınlık, kesikli çizgi.
- Kayıt listesi: sunucu tarafında sayfalama ve ada göre arama; bütün bölgeleri tek GeoJSON dosyası olarak indirme.
- Adres arama (OpenStreetMap Nominatim, isteğe bağlı Google Places): seçilen yerin hangi bölgenin içinde olduğu, değilse en yakın bölgeye uzaklığı.
- 81 il seçici ve klavye kısayolları (P çokgen, R dikdörtgen, F hepsini göster, Delete sil, Esc bırak).
- REST API (`/api/v1/zones`, `/api/v1/places`): JSON gövde, tek biçimli hata yanıtları, 404/405/415/422/429 durumları.
- Doğrulama: GeoJSON Polygon/MultiPolygon, koordinat sınırları, kapalı halka, en çok 10 000 nokta; ad, etiket, stil ve meta sınırları.
- MariaDB mekânsal sütunları; sınır kutusu ve merkez veritabanı tetikleyicilerinde geometriden türetilir.
- IP başına hız sınırı (yazma dakikada 60, arama dakikada 20), Nominatim kullanım kuralına uyan sıra ve bir günlük önbellek.
- İsteğe bağlı en çok bölge sınırı (`MAX_ZONES`), canlı demo için.
- PHPUnit testleri (yönlendirici, hız sınırı, girdi doğrulama) ve GitHub Actions: PHP 8.2, 8.3, 8.4 ve MariaDB 10.11 şema denetimi.

[Yayımlanmadı]: https://github.com/AliZafer0/pafta/compare/v0.1.0...HEAD
[0.1.0]: https://github.com/AliZafer0/pafta/releases/tag/v0.1.0
