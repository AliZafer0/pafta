# Değişiklik günlüğü

Bu dosya [Keep a Changelog](https://keepachangelog.com/tr-TR/1.1.0/) düzenini, sürüm numaraları [Anlamsal Sürümleme](https://semver.org/lang/tr/)'yi izler.

## [Yayımlanmadı]

### Eklendi

- API belge sayfası `/belgeler`: `openapi.yaml`'dan sunucuda üretilir (`Pafta\Docs\ApiBelgesi`). Etiketlere göre işlemler, parametreler, gövde alanları, yanıtlar ve kimlik gereksinimi; her işlem için curl ve fetch örneği (kopyalanabilir, klavyeyle gezilen sekmeler); GET uçlarında aynı siteye oturumla giden **Dene** formu (durum, süre, `RateLimit-Remaining`, `X-Request-Id`). Dış kitaplık yok, belgeden gelen metin kaçışlanır. `public/openapi.json` (`bin/openapi-json` ile üretilir, kaynak özetini taşır) `/openapi.json` adresinde. `tests/BelgeSayfasiTest.php`: JSON'un güncelliği, her işlemin bir kez görünmesi, `$ref` çözümü, Markdown kaçışlaması, kabuk tırnaklaması, örnek istekler ve kötü niyetli belgeyle XSS denemesi.
- API tanımı `openapi.yaml` (OpenAPI 3.1): 17 yol, 24 işlem, 26 şema; oturum, Bearer ve `X-Api-Key` kimlikleri, sorgu biçimleri (sayfalı liste, `bbox`, nokta, kapsam, sürüm), örtüşme reddi, içe/dışa aktarma, paylaşım, anahtarlar, hız sınırı ve hata yanıtları, örneklerle. `tests/OpenApiTest.php` rotalarla, hata kodlarıyla ve iç bağlantılarla tutarlılığı denetler. Belge openapi-spec-validator ile doğrulandı, gerçek yanıtlar openapi-core ile denetlendi.
- Genel hız sınırı ve istek günlüğü. Veritabanına gitmeden önce IP tavanı (`RATE_LIMIT_IP`, dakikada 1200), ardından isteği yapanın kovası: API anahtarı (`RATE_LIMIT_KEY`, 600), hesap (`RATE_LIMIT_USER`, 300), girişsiz IP (`RATE_LIMIT_ANON`, 120). Yanıtlarda `RateLimit-Limit`/`Remaining`/`Reset`/`Policy` başlıkları; 429 gövdesinde `retry_after`. Her istek `X-Request-Id` taşır ve `CACHE_DIR/logs/requests-YYYY-AA-GG.jsonl` dosyasına bir satır yazılır: yönlendirici kalıbı (belirteçler gizli), durum, süre, ağ önekine kısaltılmış IP, isteği yapan (`anon`, `user:<id>`, `key:<önek>`). Sorgu dizgesi, çerez ve gövde yazılmaz; `REQUEST_LOG_DAYS` (14) günden eski dosyalar silinir. Özet aracı `bin/istekler`. Testler: `RequestLogTest`, `RateLimitTest`, `Integration/HizSiniriApiTest`.
- API anahtarlarıyla erişim: `Authorization: Bearer pft_…` ya da `X-Api-Key`. Anahtar sahibinin yetkileriyle çalışır; kapsam `read` (yalnız okuma) ya da `write`. Süre 30/90/365 gün ya da süresiz, kullanıcı başına 10 anahtar. Yeni tablo `api_keys` (`database/schema.sql`'i yeniden çalıştır); yalnız SHA-256 özeti ve görünen önek saklanır. Yönetim uçları `GET`/`POST /api/v1/keys`, `DELETE /api/v1/keys/{id}` yalnız oturumla; anahtarla hesap işlemi `403 session_required`, okuma anahtarıyla yazma `403 read_only_key`, geçersiz anahtar `401 invalid_api_key` (oturuma düşmez, IP başına dakikada 30 deneme). `GET /api/v1/auth/me` anahtar bilgisini de döner. Arayüzde hesap penceresinde **API anahtarları** bölümü. Testler: `ApiKeyFormatTest`, `Integration/ApiAnahtariApiTest`.
- Salt okunur paylaşım bağlantısı: sahibi kendi bölgesi için 1–365 gün geçerli bir `/s/…` bağlantısı üretir; açan kişi giriş yapmadan yalnız o bölgeyi görür (harita, ölçüler, etiketler, GeoJSON indir). Uçlar `POST`/`GET`/`DELETE /api/v1/zones/{id}/share` ve `GET /api/v1/shared/{token}`. Belirteç HMAC-SHA256 ile imzalı, veritabanında saklanmaz; bölge başına nonce (`zone_shares` tablosu, `database/schema.sql`'i yeniden çalıştır) ile bütün bağlantılar tek seferde iptal edilir. Kurcalanmış, süresi dolmuş ya da iptal edilmiş bağlantıya aynı `404`. Yanıtlar `no-store`, `noindex`, `no-referrer`. Sır `SHARE_SECRET` ya da `CACHE_DIR/share-secret` (otomatik, 0600). Arayüzde **Paylaş** paneli. Testler: `ShareTokenTest`, `Integration/PaylasimApiTest`.
- Bölge sahipliği: girişliyken çizilen bölge sahibinindir ve yalnız ona görünür; sahibi **Herkese aç** ile salt okunur paylaşabilir. Girişsiz çizilenler ortak kalır. Yeni sütunlar `zones.owner_id` (users'a `ON DELETE CASCADE`) ve `zones.is_public` (`database/schema.sql`'i yeniden çalıştır). API satırlarında `ownership`, `public`, `editable`, `owner_name`; `?owner=me` süzgeci; `403 forbidden` / `401 login_required`. Okuma koşulu liste, kutu, nokta, kesişim, çakışma denetimi, kapsam ve dışa aktarmada ortak (`Auth\Access`). Ayar: `ANONYMOUS_WRITES`. Arayüzde sahiplik satırı, görünürlük düğmesi, başkasının bölgesinde salt okunur panel. Testler: `AccessTest`, `Integration/SahiplikApiTest`.
- Hesaplar: kayıt, giriş, çıkış ve oturum (`/api/v1/auth/*`, üst çubukta **Giriş** penceresi). Yeni tablolar `users` ve `sessions` (`database/schema.sql`'i yeniden çalıştır). Argon2id parola özeti, çerezde 32 baytlık belirteç ve veritabanında yalnız SHA-256 özeti, HttpOnly/SameSite=Lax çerez, 30 gün boşta / 90 gün mutlak süre, kullanıcı başına 20 oturum, hesap kilidi (10 yanlış → 15 dk), IP başına hız sınırı, var olmayan adda da aynı süre ve yanıt. Ayarlar: `REGISTRATION_OPEN`, `MAX_USERS`, `COOKIE_SECURE`. Testler: `HesapKurallariTest` (kurallar, özet, Secure algısı) ve `Integration/HesapApiTest` (çerez, sabitleme, kilit, hız sınırı, süre uzatma, oturum sınırı). Bölgeler şimdilik herkese açık.
- İçe/dışa aktarma özellik testi (`tests/GidisDonusOzellikTest.php`): tohumlu 150 rastgele bölge GeoJSON ve KML ile gidip gelir; GeoJSON kayıpsız, KML yalnız biçimin gerektirdiği yerde yuvarlar, ikinci tur sabit kalır, iki biçim aynı sonuca varır.
- Mekânsal sorguların karşılaştırmalı testi (`tests/Integration/MekanKarsilastirmaTest.php`): nokta, görünüm kutusu ve kesişim uçlarının yanıtları ışın atma ve dışbükey kırpmayla yazılmış bağımsız bir başvuru hesabıyla karşılaştırılır (delikler, çok parçalı bölgeler, sıralama, `inside`/`covers`, ortak alan payı). Uçtan uca test düzeneği `ApiSunucusu` trait'ine taşındı; her test sınıfı kendi bölge sınırıyla sunucu açar.
- Tampon bölge: seçili bölgenin dışa ya da içe, istenirse yalnız halka olarak tamponu (<kbd>B</kbd>, en çok 100 km). Kesik çizgili canlı önizleme ve alan; sonuç yeni bölge olarak kaydedilir, kaynakla örtüşmesi onaylı sayılır. Koridor aracı (<kbd>K</kbd>): çizilen çizgi boyunca verilen genişlikte bölge; genişlik panelden değişir, köşe tutamacı çıkmaz. Hesap Turf `buffer`/`difference` ile; çok köşeli sonuç sadeleştirilir. Kaynak bilgisi `meta.buffer` olarak saklanır ve sunucuda biçimi denetlenir (`ZoneInput::bufferError`).
- Daire çizimi (<kbd>C</kbd>): merkeze bas ve sürükle. Daire 96 köşeli jeodezik çokgen olarak saklanır, merkez ve yarıçap `meta.shape`'te durur. Seçili dairede merkez ve yarıçap tutamaçları, panelde metreyle yarıçap alanı ve **Çokgene çevir** (32 köşe). Sunucu `meta.shape`'i geometriyle karşılaştırır, uymazsa `422` döner. GeoJSON/KML ile gidip gelir; içe aktarılan dosyadaki uymayan `shape` özelliği atılır ve uyarı verilir. Leaflet.draw imleç ipuçları Türkçe.
- Mesafe ölçme aracı (cetvel, <kbd>M</kbd>): tıklanan noktalar arasında küresel uzaklık, parça etiketleri, toplam, son parçanın yönü, kuş uçuşu uzaklık; çift tık/<kbd>Enter</kbd> bitirir, <kbd>Backspace</kbd> son noktayı siler, **GeoJSON kopyala**.
- Geri al / yinele: araç çubuğunda iki düğme, <kbd>Ctrl</kbd>+<kbd>Z</kbd>, <kbd>Ctrl</kbd>+<kbd>Shift</kbd>+<kbd>Z</kbd>, <kbd>Ctrl</kbd>+<kbd>Y</kbd>. Çizim, silme, köşe düzenlemesi, son kayda dönüş, ad ve stil adımları (son 100) sunucuya yazılarak geri alınır. Silinen bölge geri getirilince yeni kimlik alır; komutlar bölgeyi kalıcı bir tutamakla izler, haritadan kalkmış bölge sunucudan açılır. Çokgen çizerken <kbd>Ctrl</kbd>+<kbd>Z</kbd> son köşeyi siler.
- Kaydetmeden önce çakışma denetimi: `POST`/`PUT /api/v1/zones` gövdesinde `on_overlap: "reject"` verilirse başka bölgeyle örtüşen geometri kaydedilmez, `409 overlap` döner (`message`, `blocking`, `intersections`). `allow_overlap_with` kullanıcının onayladığı bölgelere izin verir. Arayüz her kaydı bu denetimle yapar: panelde uyarı, ortak alan haritada taranır; **Yine de kaydet**, **Son kayda dön** ya da yeni çizimde **Çizimi sil**.
- Kesişim sorgusu: `GET /api/v1/zones/{id}/intersections` ve kaydedilmemiş geometri için `POST /api/v1/zones/intersections`. Uzamsal dizinle süzme, `ST_Intersects`, `ST_Intersection` ile ortak parça. Yalnız çokgen parçalardan küresel ortak alan, örtüşme/değme ayrımı, iki yönlü oran, içinde/kapsıyor ilişkisi. Arayüzde **Kesişenleri bul** (<kbd>X</kbd>), ortak alanlar haritada taranır.
- Nokta sorgusu `GET /api/v1/zones?point=boylam,enlem`: noktayı içeren bölgeler, uzamsal dizinle süzülüp `ST_Contains` ile denetlenir, en içteki önce. Kenarın üstündeki nokta `edge: true` ile işaretlenir. `Geo\Point` ayrıştırıcısı.
- Arayüz: adres aramasında "hangi bölgede" sorusu artık sunucuya sorulur (harita yalnız görünenleri tuttuğu için istemci bilemiyordu). Haritada sağ tıklama ya da uzun basma ve <kbd>N</kbd> tuşu aynı soruyu sorar; sonuçtaki bölge adları bağlantıdır.
- Görünen alana göre yükleme: `GET /api/v1/zones?bbox=batı,güney,doğu,kuzey&limit=…` sınır kutusu görünen alanla kesişen bölgeleri geometrisiyle, uzamsal dizinle ve büyükten küçüğe döner (`truncated` ile). `GET /api/v1/zones?extent=1` bütün bölgelerin kutusunu verir. Arayüz açılışta bu kutuya yerleşir, sonra kaydırdıkça yalnız görünen alanı ister ve tümü gelmiş alanları yeniden istemez. 180. meridyeni aşan kutu iki kutuya bölünür.
- İstemci önbelleği: haritadaki bölgeler 1200 ile sınırlı, görünmeyen ve en uzun süredir görülmeyenler kalkar; sunucudan gelen satırlar 5000'e kadar tarayıcıda kalır ve geri dönülünce istek atılmadan çizilir. İstenen kutular ızgaraya yuvarlanır, yarım kalan istek iptal edilir.
- Bölge sürümü: `zone_revision` tablosu ve `zones` üzerinde ekleme, güncelleme ve silme tetikleyicileri. `bbox` yanıtında `revision`, ayrıca `GET /api/v1/zones?revision=1`. Arayüz başka bir sekmenin ya da kişinin yaptığı değişikliği sürümden anlar, önbelleği boşaltır, değişeni yeniden çizer ve silineni haritadan kaldırır. Sekmeye dönünce ve dakikada bir yalnız sürüme bakılır.
- `Geo\BoundingBox`: kutu ayrıştırma (yalnız ondalık sayılar, aralık denetimi, meridyen aşımı) ve SQL koşulu; liste ve dışa aktarma ortak kullanır.
- GeoJSON içe aktarma ucu `POST /api/v1/zones/import`. FeatureCollection, Feature ya da çıplak Polygon/MultiPolygon alır. `dry_run=1` ile yalnız denetler. Varsayılan hep ya da hiç kuralıyla çalışır, `on_error=skip` verilirse geçersiz nesneler atlanır. Rapor her nesnenin sırasını ve reddedilme nedenini verir.
- Sunucuda küresel alan hesabı (`Geo\Area`, Turf.js ile aynı formül). İçe aktarılan bölgelerin alanı dosyadan alınmaz, burada hesaplanır.
- Çokgen geçerlilik denetimi (`Geo\Validity`): kesişen, kendine değen ya da üst üste binen kenarları ve alanı sıfır halkaları bulur. Kenarlar ızgaraya dağıtıldığı için 10 000 noktalık bir halka da hızla denetlenir.
- İçe aktarma arayüzü: dosya sürükle-bırak ya da seçme (`I`). Dosya önce `dry_run` ile denenir. Nesneler haritada kesik çizgiyle önizlenir, reddedilenler kırmızı görünür. Rapor penceresi nedenleri, uyarıları ve toplam alanı gösterir. Yazma ancak onaydan sonra yapılır; reddedilenleri atlama seçeneği vardır. Pencere masaüstünde sağda, telefonda altta açılır ve harita kalan alana sığdırılır.
- KML içe aktarma: aynı uç `application/vnd.google-earth.kml+xml` gövdesini de alır (`Zones\KmlImport`). Polygon ve MultiGeometry, iç halkalar, ad, açıklama, ExtendedData, klasör adlarından etiket, Style/StyleMap renkleri (`aabbggrr`) çevrilir. Kapanmamış halkalar uyarıyla kapatılır. Arayüz `.kml` dosyasını da alır; önizleme sunucunun çevirdiği GeoJSON ile çizilir.
- Dışa aktarma ucu `GET /api/v1/zones/export` (`Zones\Export`): GeoJSON ya da KML, `ids`, `q` ve `bbox` süzgeçleriyle; tek bölgede dosya adı bölgenin adından. KML'de her bölgenin stili, etiketleri ve ek alanları korunur. İki biçim de içe aktarmayla gidiş-dönüş testinden geçer.
- Dışa aktarma penceresi (`E`): seçili bölge, haritada görünenler, listede süzülenler ya da hepsi; GeoJSON ya da KML. Eski "GeoJSON" düğmesi (yalnız tarayıcıdaki bölgeleri yazıyordu) bunun yerini aldı.
- CSV alan raporu: dışa aktarma ucunda `format=csv` (`Zones\Export::csv`). Her bölge için alan (m², dönüm, hektar, km²), çevre, parça ve delik sayısı, merkez ve tarihler; toplam alan `X-Pafta-Total-Area-M2` başlığında. `excel=1` Türkçe Excel biçimini (noktalı virgül, virgül ondalık, BOM) yazar. Dışa aktarma penceresine iki seçenek olarak eklendi.
- Küresel uzunluk (`Geo\Length`, haversine, Turf.js ile aynı yarıçap) ve bölge çevresi.
- Veritabanlı uçtan uca testler (`tests/Integration`). CI bunları MariaDB servisiyle çalıştırır.

### Güvenlik

- Yazma uçlarında kaynak denetimi: başka bir siteden gelen istekler (`Origin` uyuşmazlığı, `Sec-Fetch-Site: cross-site`) `403` alır.
- İçe aktarmada sınırlar: gövde 2 MB, JSON derinliği 32, 500 nesne, toplam 50 000 nokta. Hız sınırı istek başına ve eklenen bölge başına ayrı tutulur.
- JSON yanıtlarına `X-Content-Type-Options: nosniff` eklendi.
- CSV raporunda formül gibi başlayan ad ve etiketler (`=`, `+`, `-`, `@`) `'` ile etkisizleştirilir (CSV enjeksiyonu).
- KML ayrıştırmada `DOCTYPE`/`ENTITY` içeren belgeler hiç açılmaz, ayrıştırıcı ağa çıkmaz (XXE ve varlık şişirmeye karşı).

### Düzeltildi

- Stilsiz bölge GeoJSON gidiş-dönüşünden varsayılan stille dönüyordu: dışa aktarma artık `"style": null` yazar, içe aktarma bunu görünce simplestyle alanlarını bölgenin stili saymaz.
- Geri alınan ya da yeniden çizilen bölgede köşe tutamaçları eski köşelerde çıkıyordu: Leaflet.draw'ın düzenleyicisi eski nokta dizisini tutuyordu. Artık yeni geometri düzenleyiciye bildiriliyor.
- Harita kıpırdayınca iptal edilen bölge isteği, gövdesi okunurken kesilirse başarılı sayılıyor ve "Bölgeler yüklenemedi: data.items is not iterable" uyarısı çıkıyordu.
- Köşe sürüklenip bırakılınca haritaya giden tık bölge seçimini düşürüyor, köşe düzenlemesi kapanıyordu.
- Demo uyarısı olmayan kurulumlarda harita tam boy olmuyor, sağ panelin içeriği kadar kısalıyordu.
- Kesişim sorgusunda API ile alanı (`area_m2`) verilmeden kaydedilmiş bölgenin payı (`share_of_zone`) 0 görünüyordu; alan artık geometriden hesaplanıyor.
- `MAX_ZONES` yarışı: eşzamanlı eklemeler sınırı aşabiliyordu. Sayma ve ekleme artık adlandırılmış kilit altında yapılıyor.
- `DELETE /api/v1/zones?ids[]=…` gibi dizi biçimli parametre artık uyarı üretmiyor, `400` dönüyor.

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
