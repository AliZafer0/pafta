# Üçüncü taraf kütüphaneler (yerel kopya)

Bu klasördekiler npm paketlerinin değiştirilmemiş dosyalarıdır. Eskiden unpkg.com'dan yükleniyorlardı; CSP'nin
bütün unpkg.com alanına izin vermesi gerekiyordu (bkz. docs/sorunlar.md, O3). Artık aynı kökenden sunulurlar ve
CSP'de `script-src 'self'` yeter. `views/*.php` etiketlerindeki `integrity` özetleri bu dosyalarla aynıdır;
`tests/SaticiTest.php` dosyaların özetini ve CSP'yi denetler.

| Klasör | Paket | Kaynak | Lisans |
|---|---|---|---|
| `leaflet-1.9.4/` | leaflet 1.9.4 | https://unpkg.com/leaflet@1.9.4/dist/ | BSD-2-Clause (`LICENSE`) |
| `leaflet-draw-1.0.4/` | leaflet-draw 1.0.4 | https://unpkg.com/leaflet-draw@1.0.4/dist/ | MIT (`LICENSE`, GitHub v1.0.4 etiketinden) |
| `turf-7.1.0/` | @turf/turf 7.1.0 | https://unpkg.com/@turf/turf@7.1.0/turf.min.js | MIT (`LICENSE`) |

Güncellerken: yeni sürümü indir, `openssl dgst -sha384 -binary dosya | base64` ile özeti al, görünümdeki
`integrity` değerini ve `tests/SaticiTest.php`'deki beklenen özeti değiştir, klasör adını sürümle yeniden adlandır.
