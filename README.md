<div align="center">

<img src="docs/kapak.jpg" alt="Pafta: koordinat çerçeveli harita üzerinde taralı seçili bölge, antet ve alan özeti" width="100%">

# Pafta

**Harita üzerinde bölge çiz, alanını ölç, GeoJSON olarak sakla.**<br>
Leaflet + Turf.js arayüzü, PHP REST API, MariaDB'de mekânsal sütun.

[![Canlı](https://img.shields.io/badge/canl%C4%B1-demo-d6a756?style=flat-square)](https://pafta.execore.cloud)
[![CI](https://img.shields.io/github/actions/workflow/status/AliZafer0/pafta/ci.yml?branch=main&style=flat-square&label=testler)](https://github.com/AliZafer0/pafta/actions/workflows/ci.yml)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-9b2a22?style=flat-square)](#yapı)
[![Lisans: MIT](https://img.shields.io/badge/lisans-MIT-263b5e?style=flat-square)](LICENSE)

</div>

---

Tapu paftası gibi: haritaya çokgen ya da dikdörtgen çizersin, alanı, merkezi ve sınır kutusu anında hesaplanır, bölge kendiliğinden kaydedilir. Bölgeleri adlandırabilir, renklendirebilir, listeleyip arayabilir, bir adresin hangi bölgenin içinde kaldığını görebilirsin. Arka uç küçük ve bağımsız bir PHP REST API'sidir; çerçeve kullanmaz.

🌐 [Canlı demo](https://pafta.execore.cloud) · 🐙 [@AliZafer0](https://github.com/AliZafer0) · 🧶 [Tezgâh](https://github.com/AliZafer0/tezgah)

## Sahne

- **Pafta görünümü:** harita bir kadastro paftası gibi çerçevelenir. Kenarlarda kaydırdıkça güncellenen enlem ve boylam çentikleri, köşede pafta adı, canlı ölçek, bölge sayısı ve toplam alanı gösteren bir antet bulunur.
- **Çizim ve düzenleme:** araç şeridinden ya da klavyeden (`P` çokgen, `R` dikdörtgen, `C` daire) çiz. Seçili bölge taranır ve köşeleri sürüklenerek düzenlenir. Dairenin köşeleri yerine merkezi ve yarıçapı düzenlenir.
- **Altlık:** sağ üstten **Harita** (OpenStreetMap), **Topoğrafya** (OpenTopoMap: eş yükselti eğrileri, tepe gölgelemesi) ya da **Uydu** (Sentinel-2 cloudless, 10 m). Üçü de ücretsiz ve anahtarsız; seçim hatırlanır, paylaşım sayfasında da var. Yeni bir karo kaynağı eklersen adresini CSP'nin `img-src`'sine de yaz (aşağıda, *Kurulum*); `tests/AltlikTest.php` unutulursa düşer.
- **Ölçüm:** Turf.js ile alan (m², hektar ya da km²), çevre uzunluğu ve merkez. Kaydedilen alanı sunucu aynı formülle geometriden hesaplar; istemcinin gönderdiği değer yok sayılır ([docs/ALAN-HESABI.md](docs/ALAN-HESABI.md)).
- **Kendiliğinden kayıt:** yeni bölge oluşturulur, sonraki her değişiklik aynı kaydı günceller; hızlı art arda düzenleme kopya kayıt üretmez.
- **Stil:** dolgu ve çizgi rengi, saydamlık, kalınlık, kesikli çizgi; bölgeyle birlikte saklanır.
- **Kayıt listesi:** sunucu tarafında sayfalama ve ada göre arama.
- **Dışa aktarma** (`E`): seçili bölgeyi, haritada görünenleri, listede süzülenleri ya da hepsini GeoJSON veya KML olarak indir. KML Google Earth'te ve Haritalarım'da doğrudan açılır. İki biçim de Pafta'ya geri aktarılabilir.
- **Alan raporu:** aynı pencereden CSV tablo: her bölge için alan (m², dönüm, hektar, km²), çevre, parça ve delik sayısı, merkez ve tarihler. Türkçe Excel'in çift tıklayınca açtığı biçimde ya da standart CSV olarak.
- **GeoJSON ve KML içe aktarma:** dosyayı (`.geojson`, `.json` ya da Google Earth'ten `.kml`) sayfaya sürükleyip bırak ya da "İçe aktar" düğmesiyle (`I`) seç. Dosya önce sunucuda denenir, hiçbir şey yazılmaz. Nesneler haritada kesik çizgiyle önizlenir, reddedilecekler kırmızı görünür. Rapor hangi nesnenin neden reddedildiğini, uyarıları ve geçerli bölgelerin toplam alanını gösterir. Onaylayınca yazılır. Reddedilen nesne varsa ya dosyayı düzeltirsin ya da "reddedilenleri atla" seçeneğiyle yalnız geçerlileri eklersin.
- **Adres arama:** OpenStreetMap Nominatim (isteğe bağlı Google Places). Seçilen yerin hangi bölgenin içinde olduğu, değilse en yakın bölgeye uzaklığı gösterilir.
- **81 il:** şehir seçince harita oraya gider.
- **Klavye:** `F` bütün bölgeleri gösterir, `I` GeoJSON ya da KML içe aktarır, `Delete` seçili bölgeyi siler, `Esc` çizimi ya da seçimi bırakır.
- **Telefonda:** araç şeridi haritanın altında yatay durur. Çizim sürerken **Son noktayı sil**, **Bitir** ve **Vazgeç** düğmeleri çıkar; dokunarak köşe koyup tek dokunuşla bitirilir.
- **Fare olmadan:** çizim ve ölçüm klavyeyle de yapılır. Araç seçilince haritanın ortasında nişangâh çıkar; oklar haritayı kaydırır, `Boşluk` nokta koyar, `Enter` bitirir, `Backspace` son noktayı siler. Her adım ekran okuyucuya koordinatıyla duyurulur. Sayfa başındaki atlama bağlantıları haritaya ve bölge listesine götürür, araç şeridi tek sekme durağıdır (oklarla gezilir). axe-core denetiminde ana sayfa ve `/belgeler` 0 ihlal.

> Canlı demo herkese açıktır: bölge çizip kaydedebilirsin, ama kayıtlar her gece örnek veriye sıfırlanır.

## Atölye

### API

Bütün uçların makine tarafından okunur tanımı [`openapi.yaml`](openapi.yaml) dosyasındadır (OpenAPI 3.1): yollar, parametreler, gövdeler, yanıt şemaları, hata kodları, kimlik doğrulama yolları ve örnekler. Swagger UI, Redoc, Postman ya da istemci üreticileri doğrudan okur.

**Belge sayfası:** [`/belgeler`](https://pafta.execore.cloud/belgeler) bu tanımdan üretilir. İşlemler etiketlere göre sıralanır; her birinde açıklama, parametreler, gövde alanları, yanıt kodları ve kimlik gereksinimi yazılıdır. Her işlem için curl ve fetch örneği vardır. curl örneği sunucu adresi, örnek gövde ve gerekiyorsa `Authorization: Bearer pft_…` ile yazılır. GET uçlarında **Dene** formu isteği aynı siteye tarayıcının oturumuyla gönderir. Formda durum, süre, kalan istek sayısı ve `X-Request-Id` görünür. Sayfa sunucuda oluşturulur, betik olmadan da okunur. Dış kitaplık kullanılmaz; belgeden gelen her metin kaçışlanır, açıklamalardaki Markdown yalnız kod, kalın, liste ve `https:` bağlantısı olarak çevrilir.

Sayfa ve istemciler [`public/openapi.json`](public/openapi.json)'u okur (`/openapi.json`). Bu dosya `openapi.yaml`'dan üretilir ve kaynağın SHA-256 özetini taşır. YAML değişip JSON yeniden üretilmezse `tests/BelgeSayfasiTest.php` düşer:

```bash
python3 bin/openapi-json   # PyYAML gerekir (Debian: python3-yaml)
```

- **Kodla aynı kalır:** [`tests/OpenApiTest.php`](tests/OpenApiTest.php) `public/index.php`'deki her rotanın belgede, belgedeki her ucun rotada olduğunu, koddaki her hata kodunun (`Json::error`) belgede anıldığını, `operationId`'lerin benzersiz ve iç bağlantıların (`$ref`) çözülebilir olduğunu denetler. Yeni uç eklenip belgelenmezse test düşer.
- **Şemaya uygun:** Belge [openapi-spec-validator](https://github.com/python-openapi/openapi-spec-validator) ile doğrulandı. Ayrıca gerçek bir sunucuya 49 istek (ekleme, liste, `bbox`, nokta, kesişim, örtüşme reddi, paylaşım, anahtarlar, içe aktarma, hatalar) gönderilip yanıtlar [openapi-core](https://github.com/python-openapi/openapi-core) ile belgeye karşı denetlendi. JSON yanıtların hepsi uydu; dosya indirmeleri (GeoJSON, KML, CSV) bu araçla denetlenemiyor.

```bash
python3 -m venv /tmp/oav && /tmp/oav/bin/pip install openapi-spec-validator
/tmp/oav/bin/openapi-spec-validator openapi.yaml
```

Bütün yanıtlar JSON'dur. Hatalar `{"error": "...", "message": "..."}` biçimindedir; doğrulama hataları `422` ile `details` dizisi döner. Aynı IP'den dakikada en çok 60 yazma ve 20 adres araması yapılabilir; aşılınca `429` ve `Retry-After` döner.

| Yöntem | Yol | Açıklama |
| --- | --- | --- |
| `GET` | `/api/v1/zones?page=1&limit=10&q=ad` | Sayfalı liste (`items`, `page`, `per_page`, `total`, `last_page`) |
| `GET` | `/api/v1/zones?bbox=batı,güney,doğu,kuzey&limit=500` | Haritada görünen alan: sınır kutusu bu alanla kesişen bölgeler, geometrisiyle, büyükten küçüğe (`items`, `count`, `truncated`, `revision`); aşağıya bak |
| `GET` | `/api/v1/zones?point=boylam,enlem&limit=50` | Noktayı içeren bölgeler, en içteki önce (`point`, `items`, `count`, `truncated`, `revision`); aşağıya bak |
| `GET` | `/api/v1/zones?revision=1` | Yalnız bölgelerin sürümü (`revision`): her ekleme, güncelleme ve silmede bir artar |
| `GET` | `/api/v1/zones?extent=1` | Bütün bölgelerin kapsadığı kutu ve sayı (`bbox`, `count`) |
| `GET` | `/api/v1/zones?with=geometry` | Geometrisiyle en yeni 1000 bölge (eski biçim) |
| `GET` | `/api/v1/zones/export?format=kml&ids=1,2` | GeoJSON ya da KML dosyası olarak indirme; aşağıya bak |
| `GET` | `/api/v1/zones/{id}` | Tek bölge |
| `GET` | `/api/v1/zones/{id}/intersections` | Bu bölgeyle kesişen ya da ona değen bölgeler, ortak alanlarıyla; aşağıya bak |
| `POST` | `/api/v1/zones/intersections` | Kaydedilmemiş bir geometriyle kesişenler (`{"geometry": …, "exclude": id}`) |
| `POST` | `/api/v1/zones` | Yeni bölge (`201`) |
| `POST` | `/api/v1/zones/import` | GeoJSON ya da KML dosyasından toplu ekleme (`201`); aşağıya bak |
| `PUT` | `/api/v1/zones/{id}` | Yalnız gönderilen alanları günceller |
| `DELETE` | `/api/v1/zones/{id}` | Bölgeyi siler |
| `DELETE` | `/api/v1/zones?ids=1,2,3` | En çok 100 bölgeyi siler |
| `GET` | `/api/v1/places?q=...&provider=osm` | Adres / yer arama |

```json
{
  "name": "Havalimanı",
  "geometry": { "type": "Polygon", "coordinates": [[[30.786, 36.923], [30.776, 36.882], [30.818, 36.874], [30.786, 36.923]]] },
  "area_m2": 8928488.2,
  "tags": ["ulaşım"],
  "style": { "fill": "#1e3a8a", "stroke": "#5b9cff", "weight": 2, "fillOpacity": 0.25, "dashArray": "6 6" },
  "meta": { "kaynak": "elle çizim" }
}
```

### Görünen alana göre yükleme

Arayüz bölgeleri bir kerede değil, haritanın görünen alanına göre ister. Açılışta `extent=1` ile bütün bölgelerin kutusu alınır ve harita oraya yerleşir. Sonra her kaydırma ve yakınlaştırmada, görünen alanın biraz taşkını için `bbox` isteği gider. Gelen bölgeler tarayıcıda önbelleğe alınır; ayrıntısı aşağıda.

```bash
curl 'https://pafta.execore.cloud/api/v1/zones?bbox=30.5,36.8,30.8,36.95&limit=200'
```

- Sorgu `bbox_geom` sütununun uzamsal dizinini kullanır (`MBRIntersects`). Binlerce bölgede de yalnız görünenler okunur.
- Sıra büyükten küçüğe: sınıra (`limit`, en çok 1000, öntanımlı 500) takılınca önce büyük bölgeler gelir. `truncated: true` ise arayüz yakınlaştırmayı önerir.
- `batı > doğu` olan kutu 180. meridyeni aşar ve iki kutuya bölünür (Pasifik'te kaydırılmış harita). Arayüz sonsuz kayan haritanın boylamını −180…180 aralığına sarar.
- Sayılar yalnız ondalık yazılabilir (`1e1`, `0x10`, `NaN` geçmez). Geçersiz kutu `400 invalid_bbox` döner. Aynı kural dışa aktarmadaki `bbox` için de geçerlidir.

#### İstemci önbelleği

Kaydırıp geri dönmek yeni istek atmaz, binlerce bölgede de harita ağırlaşmaz. Önbellek üç katmandan oluşur:

| Katman | Sınır | Ne yapar |
| --- | --- | --- |
| Haritadaki bölgeler | 1200 | Sınır aşılınca görünen alanın dışında kalan ve en uzun süredir görülmeyen bölgeler haritadan kalkar. Seçili, düzenlenen ya da kaydedilmekte olan bölgeye dokunulmaz. |
| Satır önbelleği | 5000 | Sunucudan gelen satırlar burada kalır. En eski kullanılan önce düşer. Haritadan kalkmış bir bölgeye geri dönülünce istek atılmadan buradan çizilir. |
| Kapsama kutuları | 40 | Sınıra takılmadan tümü gelmiş kutular. Görünen alan bunlardan birinin içindeyse istek gitmez. Satır önbelleğinden düşen bir satır, onu içeren kutuları da geçersiz kılar. |

- İstenen kutu, görünen genişliğin yarısına yakın ve 2'nin kuvveti derecelik bir ızgaraya dışa doğru yuvarlanır. İleri geri kaydırınca aynı kutular istenir.
- Harita kaydırılmaya devam ederse yarım kalan istek iptal edilir (`AbortController`); yalnız son görünen alanın yanıtı işlenir.
- **Sürüm:** `zone_revision` tablosundaki sayacı `zones` üzerindeki tetikleyiciler her ekleme, güncelleme ve silmede bir artırır. `bbox` yanıtı sayacı satırlarla aynı anlık görüntüden okur. Arayüz kendi yazdıklarını sayar. Sürüm bunun ötesinde ilerlediyse değişikliği başka bir sekme ya da kişi yapmıştır: satır önbelleği ve kapsama kutuları boşaltılır.
- **Uzlaştırma:** Taze yanıtta değişmiş görünen bölge yeniden çizilir. Kutu tam geldiyse kutunun içinde olup yanıtta olmayan bölge başka yerde silinmiştir ve haritadan kalkar. İstek gittikten sonra yerelde kaydedilmiş bölgeler bu karşılaştırmanın dışında tutulur.
- Sekmeye dönünce ve sekme açıkken dakikada bir `revision=1` ile yalnız sürüme bakılır.
- Antetteki bölge sayısının üstüne gelince haritadaki ve önbellekteki bölge sayısı, istek sayısı ve önbellekten karşılanan gezinmeler görünür.

### Nokta sorgusu: bu yer hangi bölgede?

```bash
curl 'https://pafta.execore.cloud/api/v1/zones?point=30.7008,36.8871'
```

```json
{ "point": [30.7008, 36.8871], "count": 2, "truncated": false, "revision": 41,
  "items": [
    { "edge": false, "id": 12, "name": "Kaleiçi", "area_m2": 351204.8, "bbox": { "type": "Polygon", "…": "…" }, "style": { "…": "…" }, "created_at": "…", "updated_at": "…" },
    { "edge": false, "id": 3, "name": "Muratpaşa", "area_m2": 91827340.1, "…": "…" }
  ] }
```

- Önce sınır kutusu uzamsal dizinle süzülür (`MBRContains(bbox_geom, nokta)`), sonra yalnız kalan adaylarda gerçek geometri denetlenir (`ST_Contains(geometry_geom, nokta)`). On binlerce bölgede de birkaç satır okunur.
- Sıra küçükten büyüğe: iç içe bölgelerde (mahalle, ilçe, il) en içteki başta gelir. `limit` öntanımlı 50, en çok 200.
- Delikteki nokta delikli bölgede sayılmaz. Çok parçalı bölgede herhangi bir parçanın içindeki nokta sayılır; parçaların arası sayılmaz.
- **Sınır:** MariaDB, kenarın tam üstündeki noktayı da içeride sayar (OGC tanımından farklı). Bu durumda öğe `edge: true` taşır (`ST_Touches`). Komşu iki parselin ortak kenarındaki nokta ikisinde de çıkar.
- Varsayılan yanıtta geometri yoktur, yalnız haritayı yerleştirmeye yetecek `bbox` ve `style` vardır. Geometri için `with=geometry` ekle.
- Hesap boylam-enlem düzlemindedir. Kenarları birkaç kilometreden kısa bölgelerde küresel hesaptan farkı ölçülemez; kıta ölçeğinde bir çokgenin uzun kenarlarında küçük sapma olabilir.
- Geçersiz nokta `400 invalid_point` döner; sayılar `bbox`'taki gibi yalnız ondalık yazılır.

Arayüzde adres arayınca, haritada bir noktaya sağ tıklayınca (dokunmatikte uzun basınca) ya da <kbd>N</kbd> ile haritanın ortasını sorunca bu uç çağrılır. Harita yalnız görünen bölgeleri tuttuğu için bu soru tarayıcıda değil sunucuda cevaplanır. Sonuçtaki adlar bağlantıdır; haritada olmayan bölge sunucudan getirilip seçilir. Hiçbir bölgede değilse haritadakiler arasında en yakın olanı ve uzaklığı yazılır.

### Kesişim sorgusu: hangi bölgeler üst üste biniyor?

```bash
curl 'https://pafta.execore.cloud/api/v1/zones/12/intersections'
curl -X POST -H 'Content-Type: application/json' \
  -d '{"geometry":{"type":"Polygon","coordinates":[[[30.70,36.88],[30.71,36.88],[30.71,36.89],[30.70,36.89],[30.70,36.88]]]}}' \
  'https://pafta.execore.cloud/api/v1/zones/intersections'
```

```json
{ "area_m2": 99512.4, "count": 2, "overlapping": 1, "truncated": false,
  "items": [
    { "id": 3, "name": "Kaleiçi", "kind": "overlap", "relation": "inside", "overlap_m2": 99512.4,
      "share_of_query": 1, "share_of_zone": 0.18, "overlap": { "type": "Polygon", "…": "…" }, "area_m2": 555042.2, "style": { "…": "…" } },
    { "id": 7, "name": "Liman", "kind": "touch", "relation": null, "overlap_m2": 0, "share_of_query": 0, "share_of_zone": 0, "overlap": null, "…": "…" }
  ] }
```

- Aday bölgeler sınır kutusunun uzamsal diziniyle süzülür (`MBRIntersects`), sonra geometriler `ST_Intersects` ile denetlenir. Ortak parça `ST_Intersection` ile çıkarılır.
- **Ortak alan** (`overlap_m2`) yalnız ortak parçanın çokgenlerinden, Pafta'nın her yerde kullandığı küresel formülle hesaplanır. Ortak kenar bir çizgi, ortak köşe bir noktadır; alanları yoktur. 0,5 m²'nin altındaki ortak alan `kind: "touch"` (değme), üstü `"overlap"` (örtüşme) sayılır. Böylece çizim titremesinden doğan kıl kadar şeritler örtüşme gibi görünmez.
- `share_of_query`: ortak alanın sorulan geometriye oranı; `share_of_zone`: öbür bölgeye oranı. `relation`: `inside` (sorulan geometri onun içinde), `covers` (onu tamamen kapsıyor) ya da `null`.
- Sıra: ortak alanı büyükten küçüğe, değenler sonda. En çok 200 aday döner; fazlası `truncated: true`.
- `POST` ucu kaydedilmemiş (çizilen ya da düzenlenen) geometriler içindir. Geometri kayıttaki gibi denetlenir: Polygon/MultiPolygon, kapalı halkalar, kendini kesmeyen kenarlar. `exclude` ile düzenlenen bölgenin kendisi dışarıda bırakılır. Yazma yapmadığı için aynı köken denetimi yoktur; IP başına dakikada 120 istekle sınırlıdır.

Arayüzde seçili bölgenin **Kesişenleri bul** düğmesi (<kbd>X</kbd>) o anki geometriyi, yani kaydedilmemiş düzenlemeyi de gönderir. Ortak alanlar haritada kesik çizgili ve taranmış olarak gösterilir. Listedeki ad o bölgeyi seçer. Seçim değişince ya da bölge düzenlenince eski sonuç kalkar.

### Kaydetmeden önce çakışma denetimi

`POST /api/v1/zones` ve `PUT /api/v1/zones/{id}` gövdesine iki isteğe bağlı alan eklenebilir:

```json
{ "name": "Bağ", "geometry": { "…": "…" }, "on_overlap": "reject", "allow_overlap_with": [12] }
```

- `on_overlap: "reject"`: geometri başka bir bölgeyle örtüşüyorsa (ortak alan 0,5 m²'den büyükse) kayıt yapılmaz, `409 overlap` döner. Yanıtta kullanıcıya gösterilebilir bir `message` ("Bu bölge "Tarla" ile örtüşüyor."), engel olan bölgelerin kimlikleri (`blocking`) ve kesişim sorgusunun tam yanıtı (`intersections`) vardır.
- `allow_overlap_with`: bu bölgelerle örtüşmeye izin verilir. Kullanıcı uyarıyı görüp "yine de kaydet" dediyse istemci engel olan kimlikleri buraya koyup isteği yineler.
- Varsayılan `"allow"`: eski istemciler ve içe aktarma etkilenmez. Yalnız değme (ortak kenar ya da köşe) engel değildir. Geometri gönderilmeyen güncellemede (yalnız ad ya da görünüm) denetim yapılmaz.
- Denetim ile yazma aynı işlemde değildir: iki kişi aynı anda çakışan iki bölge kaydederse ikisi de geçebilir. Kesin kural gerekiyorsa sonradan **Kesişenleri bul** ile bakılmalı.

Arayüz her kaydı bu denetimle yapar. Çizilen ya da düzenlenen bölge başka bir bölgeyle örtüşürse kaydedilmez. Panelde hangi bölgeyle ne kadar örtüştüğü yazar, ortak alan haritada taranır. **Yine de kaydet** o bölgelerle örtüşmeye izin verip kaydeder (aynı bölgeler için bir daha sorulmaz). **Son kayda dön** düzenlemeyi geri alır; hiç kaydedilmemiş yeni çizimde bu düğme **Çizimi sil** olur. Uyarıdan sonra düzenlemeyi sürdürüp çakışmayı gidermek de yeter: bir sonraki kayıt yeniden denetler.

### Mesafe ölçme

Araç çubuğundaki cetvel ya da <kbd>M</kbd>. Haritada noktaları tıkla; her parçanın uzunluğu ortasında, toplam uzunluk sağ üstteki kutuda yazar. İmleç son noktadan ayrılırken canlı parça da hesaba girer.

- Uzaklıklar küresel (büyük daire, Turf `distance`), harita izdüşümünden etkilenmez.
- Kutuda parça sayısı, son parçanın uzunluğu ve yönü (derece ve 16'lık pusula: K, KKD, KD…) ve baştan sona kuş uçuşu uzaklık yazar.
- Çift tık ya da <kbd>Enter</kbd> bitirir; çizgi haritada kalır, **Sürdür** ile nokta eklemeye devam edilir. <kbd>Backspace</kbd> ya da <kbd>Ctrl</kbd> + <kbd>Z</kbd> son noktayı siler, <kbd>Esc</kbd> ya da **Temizle** ölçümü kaldırır.
- **GeoJSON kopyala** ölçümü `LineString` olarak panoya koyar (`uzunluk_m` özelliğiyle).
- Ölçerken bölgelerin üstüne de nokta konur; bölge seçilmez. Ölçüm sunucuya kaydedilmez.

### Daire çizimi

Araç çubuğundaki daire ya da <kbd>C</kbd>. Merkeze bas ve sürükle; yarıçap imlecin yanında yazar.

- **Saklama:** Daire, merkezden her yöne yarıçap kadar giden 96 köşeli jeodezik bir çokgen olarak saklanır. Köşeler küre üzerinde hesaplanır: büyük bir daire Mercator haritada kuzey yarısı biraz büyük görünür, ama yerde gerçekten yuvarlaktır. Alan, çakışma denetimi, kesişim ve dışa aktarma bu çokgenle çalışır. 96 köşeli çokgenin alanı πr²'den yalnız %0,07 küçüktür.
- **Merkez ve yarıçap:** `meta.shape` alanında `{"type": "circle", "center": [boylam, enlem], "radius_m": r}` olarak durur. Sunucu bu bilgiyi geometriyle karşılaştırır: dış halkanın her köşesi merkezden r kadar uzakta değilse (‰5 pay) `422` döner. Yarıçapı değiştirip geometriyi değiştirmeyen bir istemci kaydı bozamaz.
- **Düzenleme:** Seçili dairede köşe tutamaçları yerine iki tutamaç çıkar: ortadaki merkezi taşır, kenardaki yarıçapı değiştirir. Yarıçap panelde metre olarak da yazılabilir (0,5 m ile 1000 km arası). **Çokgene çevir** daireyi köşeleri sürüklenebilen 32 köşeli bir çokgene indirir. Hepsi geri alınabilir.
- **İçe ve dışa aktarma:** GeoJSON'da `shape` özelliği olarak, KML'de `ExtendedData` içinde JSON metni olarak gider ve geri alınınca yine daire olur. Başka bir kaynaktan gelen ve geometriye uymayan `shape` özelliği kaydı reddettirmez: atılır, uyarı verilir, bölge düz çokgen olarak alınır.

### Tampon bölge ve koridor

Bir bölgenin çevresinde belli bir mesafedeki alan (ör. bir dere yatağının 50 m'lik koruma bandı) ya da bir yolun iki yanındaki şerit, elle çizilmeden oluşturulur.

- **Seçili bölgenin tamponu:** Paneldeki **Tampon bölge** bölümü ya da <kbd>B</kbd>. Mesafe metre olarak yazılır (en çok 100 km), **dışa** ya da **içe** seçilir. Harita kesik çizgili bir önizleme ve alanı gösterir; **Tampon bölge oluştur** (ya da <kbd>Enter</kbd>) onu yeni bir bölge olarak kaydeder. Yeni bölgenin adı kaynağın adından gelir, rengi kaynağınkidir, çizgisi kesiktir.
- **Yalnız halka:** Dışa tamponda kaynak bölge çıkarılır, geriye bölgeyi saran şerit kalır. İçe tamponda bölgenin kenarı boyunca içeride kalan şerit kalır. Sonuç delikli bir çokgendir.
- **Koridor:** Araç çubuğundaki koridor aracı ya da <kbd>K</kbd>. Yolun, borunun ya da derenin çizgisi tıklanır (en çok 300 nokta). Çizgi boyunca, uçları yuvarlak, son kullanılan genişlikte (ilk seferde 20 m) bir bölge oluşur. Seçili koridorun genişliği panelden değiştirilir. Koridor çizgisinden türediği için köşe tutamaçları çıkmaz.
- **Hesap:** Tampon tarayıcıda [Turf](https://turfjs.org/)'ün `buffer` işleviyle alınır. Geometri merkezine göre azimut eşuzaklık izdüşümüne çevrilir, JSTS ile tamponlanır ve geri çevrilir. Böylece girinti çıkıntılar, birbirine değen kollar ve içe tamponda ikiye bölünen parçalar doğru çözülür; sonuç gerekirse MultiPolygon olur. Tamponun tümüyle sildiği içe tampon reddedilir. Köşe sayısı 5 000'i aşarsa sonuç sadeleştirilir. Halka için `turf.difference` kullanılır.
- **Örtüşme:** Halka olmayan tampon kaynağıyla örtüşür; bu bilinçli bir örtüşme sayılır ve sorulmaz. Başka bölgelerle örtüşürse her zamanki uyarı çıkar.
- **Kaynak bilgisi:** `meta.buffer` alanında durur: bölge tamponu için `{"source": "zone", "distance_m": -200, "ring": true, "of": 12, "of_name": "Parsel"}`, koridor için `{"source": "line", "distance_m": 10, "line": [[boylam, enlem], …]}` (`distance_m` koridorun yarı genişliğidir). Sunucu bu alanın biçimini denetler (kaynak türü, mesafe sınırı, 2–300 noktalık çizgi, bilinmeyen alan yok), ama geometriyle karşılaştırmaz: bilgi içindir. Panelde "Kaynak" satırı olarak görünür.

### Hesaplar

Üst çubuktaki **Giriş** düğmesi giriş ve kayıt penceresini açar. Girişli kullanıcının çizdiği bölgeler onundur; aşağıdaki [Bölge sahipliği](#bölge-sahipliği) bölümüne bak.

| Yöntem | Yol | Açıklama |
| --- | --- | --- |
| `GET` | `/api/v1/auth/me` | Oturumdaki kullanıcı (`{"user": {...}}`), oturum yoksa `{"user": null}` |
| `POST` | `/api/v1/auth/register` | `{"username", "password"}` → `201`, oturum da açılır. Ad alınmışsa `409 username_taken` |
| `POST` | `/api/v1/auth/login` | `{"username", "password"}` → `200`; yanlışsa `401 invalid_credentials`, kilitliyse `429 account_locked` |
| `POST` | `/api/v1/auth/logout` | Bu oturumu kapatır; `{"everywhere": true}` bütün cihazlardakini (`closed_sessions`) |

- **Kullanıcı adı:** 3–32 karakter, yalnız İngilizce küçük harf, rakam ve tek tek `.` `_` `-`, harf ya da rakamla başlayıp biter. Büyük harf küçültülür (`Ali` ile `ali` aynı hesap). ASCII'ye sınırlı, böylece benzer görünen harflerle (Kiril `а`) başkasının adı taklit edilemez. `admin`, `pafta` gibi adlar ayrılmış. Veritabanında da `CHECK` ile denetlenir.
- **Parola:** en az 10 karakter (bayt değil), en çok 1024 bayt. Çok yaygın parolalar, 4'ten az farklı karakterli olanlar ve kullanıcı adını içerenler reddedilir. Argon2id ile özetlenir (19 MiB, 2 tur: OWASP'ın en düşük önerisi; herkese açık kayıtta sunucuyu yormaz). Öntanımlı ayarlar değişirse eski özet ilk başarılı girişte yenilenir.
- **Oturum:** 32 rastgele baytlık belirteç `pafta_oturum` çerezinde durur. Çerez `HttpOnly` ve `SameSite=Lax`; HTTPS'te (Cloudflare gibi vekil arkasında da) `Secure`. Veritabanında belirtecin yalnız SHA-256 özeti tutulur, tablo sızsa bile oturum çalınamaz. Kullanılmayan oturum 30 günde biter, kullanıldıkça uzar ama açılışından 90 gün sonra mutlaka biter. Uzatma saatte en çok bir kez yazılır. Bir kullanıcının en çok 20 oturumu açık kalır, fazlası en eskiden kapanır. Girişte elde bir çerez varsa o oturum kapatılır (oturum sabitleme olmasın).
- **Tahmin denemeleri:** giriş IP başına dakikada 10, kayıt saatte 5 (geçersiz istekler sayılmaz). Bir hesaba art arda 10 yanlış parola o hesabı 15 dakika kilitler. Var olmayan adla girişte de sahte bir parola doğrulaması yapılır ve yanıt aynıdır: yanıt süresinden ya da iletiden adın kayıtlı olup olmadığı anlaşılmaz (kayıt ucu adın alınmış olduğunu doğal olarak söyler).
- **Ayarlar:** `REGISTRATION_OPEN=false` yeni kaydı kapatır. `MAX_USERS` hesap sayısını sınırlar (0 = sınırsız). `COOKIE_SECURE=1/0` Secure bayrağını zorlar (öntanımlı `auto`).

### Bölge sahipliği

Üç tür bölge var:

| Tür | Kim görür | Kim değiştirir | Nasıl oluşur |
|---|---|---|---|
| **Ortak** | herkes | herkes (`ANONYMOUS_WRITES=false` ise yalnız girişliler) | girişsiz çizilen ya da sahipliğinden önce kalan bölge |
| **Özel** | yalnız sahibi | yalnız sahibi | girişliyken çizilen ya da içe aktarılan bölge |
| **Açık** | herkes | yalnız sahibi | sahibi panelde **Herkese aç** dedi (`{"public": true}`) |

- **API alanları:** her bölge satırında `ownership` (`mine`, `common`, `other`), `public`, `editable`; başkasının açık bölgesinde ayrıca `owner_name`. Sahibin kimliği yanıtta yer almaz.
- **Süzgeç:** `GET /api/v1/zones?owner=me` yalnız kendi bölgelerini listeler (girişsizse boş liste).
- **Görünmezlik her yerde aynı:** liste, `bbox`, nokta sorgusu, kesişim sorgusu, kaydetmeden önceki çakışma denetimi, kapsam kutusu ve dışa aktarma aynı okuma koşulunu kullanır. Bu yüzden başkasının özel bölgesi hiçbir uçtan, örtüşme uyarısı yoluyla bile sızmaz. Görülmeyen bölge için yanıt `404`'tür; var olup olmadığı anlaşılmaz.
- **Yazma yanıtları:** görülen ama değiştirilemeyen bölgede `403 forbidden`; ortak bölgeyi girişsiz değiştirme kapalıysa `401 login_required`. `UPDATE` ve `DELETE` sorguları yazma koşulunu `WHERE`'de taşır, denetim ile yazma arasında yarış olmaz. Toplu silmede yetki olmayanlar `skipped` olarak döner.
- **`public` alanı:** yalnız kendi bölgende verilebilir; girişsiz ya da başkasının bölgesinde `422`.
- **Hesap silinince** bölgeleri de silinir (`ON DELETE CASCADE`).
- **Arayüz:** seçili bölgenin panelinde sahiplik satırı; başkasının açık bölgesinde ad, stil ve köşeler kilitlenir. Giriş ve çıkıştan sonra harita yeniden yüklenir.

### Salt okunur paylaşım bağlantısı

Kendi bölgeni, özel olsa bile, hesabı olmayan birine bir bağlantıyla gösterebilirsin. Panelde **Paylaş** → süre seç (1, 7, 30, 90 gün ya da 1 yıl) → **Bağlantı üret** → **Kopyala**. Bağlantıyı açan kişi `/s/…` sayfasında yalnız o bölgeyi görür: harita, ad, alan, çevre, etiketler, bitiş tarihi ve **GeoJSON indir**. Değiştiremez, başka bölge göremez.

| Uç | Ne yapar |
|---|---|
| `POST /api/v1/zones/{id}/share` `{"days": 30}` | bağlantı üretir → `201 {"token", "url", "expires_at", "days"}` |
| `GET /api/v1/zones/{id}/share` | `{"active": true/false, "created_at"}` |
| `DELETE /api/v1/zones/{id}/share` | bölgenin **bütün** bağlantılarını iptal eder |
| `GET /api/v1/shared/{token}` | bölge (sahiplik alanları olmadan; `shared_by`, `shared.expires_at`) |
| `GET /s/{token}` | paylaşım sayfası |

- **Yalnız sahip:** girişsiz `401`, görülmeyen bölge `404`, ortak ya da başkasının açık bölgesi `403`. Yazma uçları başka siteden gelen isteği `403` ile reddeder.
- **Belirteç:** `bölge · nonce · bitiş` yükü ve HMAC-SHA256 imzası (16 bayt), base64url; veritabanında belirteç saklanmaz. Sunucu imzayı sabit sürede karşılaştırır, yalnız tek (kanonik) yazımı kabul eder, süreyi ve bölgenin güncel nonce'unu denetler.
- **İptal:** her bölgenin `zone_shares` tablosunda bir nonce'u var. İptal satırı siler, o bölgeye verilmiş bütün bağlantılar geçersiz olur; yeni bağlantı yeni nonce alır, eski bağlantı geri gelmez. Bölge silinince paylaşımı da gider (`ON DELETE CASCADE`). Paylaşım bölgenin `updated_at`'ini değiştirmez.
- **Tek tip ret:** kurcalanmış, süresi dolmuş, iptal edilmiş ya da silinmiş bölgenin bağlantısı aynı `404 share_not_found` yanıtını alır.
- **Sızıntıya karşı:** paylaşım yanıtları `Cache-Control: no-store`, `X-Robots-Tag: noindex`, `Referrer-Policy: no-referrer` taşır; sayfa harita döşemelerini `no-referrer` ile ister, böylece adres çubuğundaki belirteç döşeme sunucusuna gitmez. Paylaşılan yanıtta sahibin kimliği yok, yalnız kullanıcı adı (`shared_by`).
- **Sır:** `SHARE_SECRET` (en az 32 karakter) verilirse o kullanılır. Verilmezse ilk paylaşımda `CACHE_DIR/share-secret` dosyası 32 rastgele baytla, `0600` izniyle oluşturulur. Sırrı değiştirmek bütün bağlantıları birden geçersiz kılar.
- **Hız sınırı:** üretme/iptal IP başına dakikada 20, görüntüleme 120 istek.

### API anahtarları

Betiklerden ve başka uygulamalardan bölgelerine oturum çerezi olmadan erişmek için. **Giriş** → **API anahtarları** bölümünde ad, kapsam ve süre seç → **Anahtar üret**. Anahtar yalnız o anda bir kez görünür; pencere kapanınca bir daha gösterilmez.

```bash
curl -H "Authorization: Bearer pft_k3x9q2m7_…" https://pafta.execore.cloud/api/v1/zones?owner=me
curl -H "X-Api-Key: pft_k3x9q2m7_…" -H "Content-Type: application/json" \
     -d '{"name":"Tarla","geometry":{"type":"Polygon","coordinates":[[[30,37],[30.01,37],[30.01,37.01],[30,37]]]}}' \
     https://pafta.execore.cloud/api/v1/zones
```

| Uç (yalnız oturumla) | Ne yapar |
|---|---|
| `GET /api/v1/keys` | anahtarların: ad, `hint` (`pft_k3x9q2m7_…`), kapsam, üretilme, son kullanım, bitiş → `{"keys", "limit"}` |
| `POST /api/v1/keys` `{"name", "scope": "read"/"write", "days": 30/90/365/null}` | `201`; anahtarın kendisi (`key`) yalnız bu yanıtta |
| `DELETE /api/v1/keys/{id}` | anahtarı hemen geçersiz kılar |

- **Kimlik:** anahtarlı istek, anahtarın sahibi giriş yapmış gibi işlenir: aynı sahiplik kuralları, anahtarla eklenen bölge sahibinin özel bölgesi olur. `GET /api/v1/auth/me` anahtarla da çalışır ve `api_key` (`hint`, `scope`) döner.
- **Kapsam:** `write` bölge ekler, değiştirir, siler, paylaşır. `read` yalnız `GET` (ve okuma sorgusu olan `POST /api/v1/zones/intersections`); öteki yazma istekleri `403 read_only_key`.
- **Hesap işlemleri anahtarla yapılmaz:** anahtar üretme ve silme, giriş, çıkış `403 session_required`. Sızan bir anahtar yeni anahtar üretemez, oturumları kapatamaz; silinince her şey biter. Yol yüzde kodlarıyla yazılsa da (`/api/v1/%6Beys`) yönlendiricinin gördüğü yol denetlenir.
- **Geçersiz anahtar oturuma düşmez:** istekte anahtar varsa çerez yok sayılır. Yanlış, silinmiş ya da süresi geçmiş anahtar `401 invalid_api_key` (`WWW-Authenticate: Bearer`) alır. IP başına dakikada 30 geçersiz denemeden sonra `429`. `Authorization: Basic …` gibi başka şemalar anahtar sayılmaz.
- **Saklama:** anahtar `pft_` + 8 karakterlik önek + 32 rastgele bayt (base64url). Veritabanında (`api_keys`) yalnız anahtarın SHA-256 özeti ve önek durur. Arama önekle yapılır, özet sabit sürede karşılaştırılır. Son kullanım en çok 5 dakikada bir yazılır. Kullanıcı silinince anahtarları da gider.
- **Sınırlar:** kullanıcı başına 10 anahtar (`409 key_limit_reached`), dakikada 10 üretme. Ad 1–60 karakter, denetim karakteri olmadan.
- **Tarayıcıdan kullanma:** API CORS izni vermez; başka bir sitedeki betik `Authorization` başlıklı istek gönderemez. Anahtarı yalnız sunucuda ya da kendi betiklerinde tut.

### Hız sınırı ve istek günlüğü

Bütün API iki adımda sınırlanır. Her yanıt `X-Request-Id` taşır; bir hata bildirirken bu kimlik verilirse günlükteki satır bulunur.

1. **IP tavanı** (`RATE_LIMIT_IP`, dakikada 1200): kimlik doğrulamadan, yani veritabanına gitmeden önce aynı adresten gelen bütün istekler (sayfalar dahil) sayılır. Rastgele çerez ya da anahtarla gelen istek seli veritabanına ulaşmaz. Tek adresten çok sayıda hesap ya da anahtar açarak da aşılamaz.
2. **İsteği yapanın sınırı** (dakikada): API anahtarı başına `RATE_LIMIT_KEY` (600), hesap başına `RATE_LIMIT_USER` (300), girişsiz istekte IP başına `RATE_LIMIT_ANON` (120). Kovalar ayrıdır; girişsiz kovanın dolması aynı adresteki hesabı etkilemez. `0` sınırı kapatır.

Uç başına sınırlar (giriş, kayıt, içe aktarma, arama, yazma…) bunlara ek olarak geçerlidir.

```
RateLimit-Limit: 600
RateLimit-Remaining: 597
RateLimit-Reset: 41
RateLimit-Policy: 600;w=60
X-Request-Id: 3f9c2a7b81d04e65
```

Sınır aşılınca `429 too_many_requests`, `Retry-After` başlığı ve gövdede `retry_after` (saniye) döner. Başlıklar [IETF RateLimit taslağına](https://datatracker.ietf.org/doc/draft-ietf-httpapi-ratelimit-headers/) uyar. Sayaçlar `CACHE_DIR/rl` altında küçük dosyalarda tutulur; Redis gibi ek bir servis gerekmez. Cloudflare arkasında gerçek IP için Apache'de `mod_remoteip` (`CF-Connecting-IP`) açık olmalı.

**İstek günlüğü** `CACHE_DIR/logs/requests-YYYY-AA-GG.jsonl` dosyalarına (UTC) her istek için bir satır yazar:

```json
{"t":"2026-12-29T10:11:12.345Z","id":"3f9c2a7b81d04e65","m":"GET","p":"/api/v1/zones/{id}","s":200,"ms":12.4,"ip":"203.0.113.0/24","a":"key:k3x9q2m7","rl":false}
```

- **Kişisel veri en aza indirilir:** IP ağ önekine kısaltılır (IPv4 /24, IPv6 /48). Sorgu dizgesi, çerez, gövde ve tarayıcı kimliği yazılmaz. Yol, yönlendiricinin eşleştirdiği kalıptır (`/s/{token}`); eşleşmeyen yollarda sayılar ve uzun parçalar gizlenir. Paylaşım belirteci ve API anahtarı günlüğe düşmez, anahtarlı istekte yalnız anahtarın görünen öneki (`key:k3x9q2m7`) yazılır.
- **Saklama:** `REQUEST_LOG_DAYS` (14) günden eski dosyalar kendiliğinden silinir. Dosyalar `0640`, dizin `0750` izniyle açılır. `REQUEST_LOG=false` günlüğü kapatır; `REQUEST_LOG_DIR` yerini değiştirir. Günlük yazılamazsa istek etkilenmez.
- **Özet:** `php bin/istekler` bugünün özetini verir: durum sınıfları, en çok çağrılan uçlar (p50/p95 süre, 5xx), en çok istek yapanlar ve sınıra takılanlar. `php bin/istekler --son 60` son bir saati, `php bin/istekler --id 3f9c…` tek bir isteği gösterir.

### Geri al / yinele

Araç çubuğundaki iki düğme ya da <kbd>Ctrl</kbd> + <kbd>Z</kbd> (geri al), <kbd>Ctrl</kbd> + <kbd>Shift</kbd> + <kbd>Z</kbd> ve <kbd>Ctrl</kbd> + <kbd>Y</kbd> (yinele); macOS'ta <kbd>Cmd</kbd>. Düğmenin ipucu sıradaki adımı söyler ("Geri al: renk").

- **Kapsam:** çizim, silme, köşe düzenlemesi, dairenin merkezi ve yarıçapı, **Çokgene çevir**, **Son kayda dön**, ad, renk, dolgu ve çizgi. Son 100 adım tutulur. Dolgu sürgüsünün art arda hareketleri tek adım sayılır. İçe aktarma ve başka sekmelerden gelen değişiklikler geçmişe girmez.
- **Sunucuya yazılır:** her adım her zamanki kayıt yoluyla gider (çakışma denetimi dahil). Silmeyi geri almak bölgeyi yeniden oluşturur; bölge yeni bir kimlik alır ve sonraki adımlar onu bulmaya devam eder. Çizimi geri almak bölgeyi sunucudan siler.
- **Haritada olmayan bölge:** görünen alan değişince haritadan kalkmış bir bölgenin adımı geri alınırken bölge sunucudan açılır ve haritada gösterilir. Bu arada başka yerde silinmişse adım atlanır ve söylenir.
- Çokgen çizerken <kbd>Ctrl</kbd> + <kbd>Z</kbd> son köşeyi siler. Ad kutusunda tarayıcının kendi geri alması çalışır.
- Geçmiş sayfa yenilenince sıfırlanır.

### GeoJSON içe aktarma

`POST /api/v1/zones/import` gövdesi GeoJSON belgesinin kendisidir. Belge FeatureCollection, tek bir Feature ya da çıplak bir Polygon/MultiPolygon olabilir. İçerik türü `application/geo+json` ya da `application/json` olmalıdır.

```bash
curl -X POST 'https://pafta.execore.cloud/api/v1/zones/import?dry_run=1' \
     -H 'Content-Type: application/geo+json' --data-binary @bolgeler.geojson
```

| Sorgu | Etkisi |
| --- | --- |
| `dry_run=1` | Yalnız denetler, hiçbir şey yazmaz. Yanıtta hangi bölgelerin ekleneceği ve alanları döner (`200`). |
| `on_error=skip` | Geçersiz nesneler atlanır, geçerliler yazılır. Varsayılan `reject`: tek bir geçersiz nesne varsa hiçbir şey yazılmaz (`422 import_invalid`). |

- **Eşleme:** ad `name`/`ad`/`title` özelliğinden, etiketler `tags` özelliğinden (dizi ya da virgüllü metin) alınır. Stil Pafta'nın `style` nesnesinden ya da simplestyle alanlarından (`fill`, `stroke`, `stroke-width`, `fill-opacity`, `stroke-opacity`) okunur. Kalan özellikler ve nesnenin `id` değeri `meta` içine (`kaynak_id`) yazılır. Pafta'nın dışa aktarma çıktısı (GeoJSON ya da KML) olduğu gibi geri alınabilir.
- **Alan:** sunucuda hesaplanır, dosyadaki `area_m2` yok sayılır. Arayüzle aynı formül ve yarıçap kullanılır (Turf.js 7, küresel alan, R = 6 371 008,8 m).
- **Geçerlilik:** kendini kesen, kendine değen ya da üst üste binen kenarlar, doğru üzerinde kalan (alanı sıfır) halkalar reddedilir. Rapor hangi nesnenin neden reddedildiğini sırasıyla (`index`) söyler.
- **Uyarılar:** yükseklik değerleri atılır. Geçersiz stil varsayılan stille, 8 KB'yi aşan ek özellikler saklanmadan geçilir. Bunlar nesneyi reddettirmez, raporda uyarı olarak görünür.
- **Koordinat sistemi:** yalnız WGS 84 (boylam, enlem). Belgede başka bir `crs` belirtilmişse dosyanın tamamı reddedilir.
- **Sınırlar:** gövde en çok 2 MB (`IMPORT_MAX_BYTES`), en çok 500 nesne, dosyada toplam en çok 50 000 nokta, bölge başına en çok 10 000 nokta. JSON iç içelik derinliği en çok 32'dir. `MAX_ZONES` aşılacaksa hiçbir şey yazılmaz (`507`, yanıtta `remaining`).
- **Hız:** aynı IP'den dakikada en çok 10 içe aktarma isteği (deneme dahil) ve on dakikada en çok 1000 bölge.

#### KML

Aynı uç KML de alır: içerik türü `application/vnd.google-earth.kml+xml` (ya da `application/xml`, `text/xml`). KML önce GeoJSON'a çevrilir, sonra yukarıdaki kurallarla denetlenir. Denemede (`dry_run=1`) çevrilmiş belge yanıtın `geojson` alanında döner.

```bash
curl -X POST 'https://pafta.execore.cloud/api/v1/zones/import?dry_run=1' \
     -H 'Content-Type: application/vnd.google-earth.kml+xml' --data-binary @bolgeler.kml
```

- Her `Placemark` bir nesnedir. `Polygon` çokgen olur; birden çok çokgen içeren `MultiGeometry` tek bir MultiPolygon olur. İç halkalar (`innerBoundaryIs`) delik olarak korunur. Nokta ve çizgiler raporda reddedilmiş görünür.
- Ad `name`'den alınır. `description` ve `ExtendedData` alanları (`Data`, `SimpleData`) `meta`'ya, `Placemark`'ın `id`'si `kaynak_id`'ye yazılır. İçinde bulunduğu `Folder` adları etiket olur.
- Stil Placemark'ın kendi `Style`'ından ya da `styleUrl`'in gösterdiği `Style`/`StyleMap` (normal) tanımından okunur. KML renkleri (`aabbggrr`) dolgu/çizgi rengine ve saydamlığa çevrilir; `<fill>0</fill>` saydam dolgu demektir.
- Kapanmamış halkalar kapatılır ve uyarı verilir.
- Güvenlik: `DOCTYPE` ya da `ENTITY` içeren belge ayrıştırılmadan reddedilir (XXE ve varlık şişirme saldırılarına karşı). Ayrıştırıcı ağa çıkmaz. KMZ desteklenmez; arşivi açıp içindeki `doc.kml`'yi yükle.

### Dışa aktarma

`GET /api/v1/zones/export` bölgeleri dosya ya da alan raporu olarak indirir (`Content-Disposition: attachment`). Tek bölgede dosya adı bölgenin adından türetilir (`kuzey-tarla.kml`), birden çoğunda `pafta-YYYY-AA-GG`.

```bash
curl -OJ 'https://pafta.execore.cloud/api/v1/zones/export?format=kml&bbox=30.5,36.8,30.8,36.95'
```

| Sorgu | Etkisi |
| --- | --- |
| `format=geojson` \| `kml` \| `csv` | Dosya biçimi (varsayılan `geojson`); `csv` alan raporudur |
| `excel=1` | CSV'yi Türkçe Excel biçiminde yaz |
| `ids=1,2,3` | Yalnız bu bölgeler (en çok 1000) |
| `q=ad` | Adında bu metin geçenler |
| `bbox=batı,güney,doğu,kuzey` | Sınır kutusu bu alanla kesişenler (arayüzde "haritada görünenler") |

- Süzgeçler birlikte verilebilir, hepsi sağlanmalıdır. Hiçbiri yoksa bütün bölgeler gelir. Eşleşen yoksa `404`.
- Bir dosyada en çok 5000 bölge. Fazlası varsa `X-Pafta-Truncated: 1` başlığı gelir; `X-Pafta-Count` dosyadaki bölge sayısıdır.
- **GeoJSON:** ad, etiketler, alan, Pafta'nın `style` nesnesi ve başka araçlar için simplestyle alanları (`fill`, `stroke`, `stroke-width`, `fill-opacity`, `stroke-opacity`). `meta` alanları düz özellik olarak yazılır, nesnenin `id`'si bölge kimliğidir.
- **KML:** her bölgeye bir `Style` (renkler `aabbggrr`), `Placemark` kimliği `pafta-<kimlik>`. Etiketler, alan ve `meta` alanları `ExtendedData`'da; MultiPolygon, `MultiGeometry` olur, delikler `innerBoundaryIs` olarak korunur.
- **CSV alan raporu:** sütunlar `kimlik, ad, etiketler, alan_m2, alan_donum, alan_hektar, alan_km2, cevre_m, parca, delik, merkez_enlem, merkez_boylam, olusturuldu, guncellendi`. Dönüm 1000 m²'dir. Çevre, bütün halkaların (delikler dahil) haversine uzunluğudur; arayüzdeki Turf.js ile aynı yarıçap. Merkez veritabanının `ST_Centroid` değeridir, tarihler UTC ISO 8601.
  - Standart CSV: virgül ayraç, nokta ondalık, CRLF (RFC 4180). `excel=1`: noktalı virgül ayraç, virgül ondalık ve UTF-8 BOM; Türkçe Excel Türkçe harfleri bozmadan açar.
  - Toplam alan `X-Pafta-Total-Area-M2` başlığında gelir; dosyaya toplam satırı yazılmaz, tablo makine için de okunur kalır.
  - `=`, `+`, `-`, `@`, sekme ya da satır başıyla başlayan ad ve etiketlerin önüne `'` konur. Böylece elektronik tablo onları formül olarak çalıştırmaz (CSV enjeksiyonu).
  - Geometri yazılmaz; CSV Pafta'ya geri aktarılamaz.
- Stilsiz bölgede GeoJSON'a `"style": null` yazılır: simplestyle alanları başka araçlar için varsayılan renkleri taşır, Pafta geri okurken bunları bölgenin stili saymaz. KML'de "stilsiz" diye bir şey yoktur; KML'den dönen stilsiz bölge varsayılan renkleri açıkça taşır.
- Gidiş-dönüş testleri (`tests/ExportTest.php`), dışa aktarılan dosyanın içe aktarıldığında aynı adı, etiketleri, stili ve geometriyi verdiğini denetler. Özellik testi (`tests/GidisDonusOzellikTest.php`) bunu tohumlu rastgele 150 bölgeyle yapar: dışbükey, delikli ve çok parçalı şekiller, 0 boylamı ve 180. meridyen yakınları, Türkçe, emoji ve XML özel karakterli adlar. GeoJSON'da geometri bit bit aynı döner. KML koordinatı 7 ondalığa (≈1 cm), saydamlığı 1/255'e yuvarlar, meta değerlerini metne çevirir; gerisi aynıdır. İkinci turda iki biçim de belgeyi değiştirmez.

```json
{
  "imported": 2,
  "zones": [{ "index": 0, "id": 41, "name": "Liman", "area_m2": 495453.31 }, { "index": 2, "id": 42, "name": "Bölge-3F0A", "area_m2": 1204.5 }],
  "report": {
    "total": 3, "valid": 2, "invalid": 1,
    "errors": [{ "index": 1, "name": "Çarşı", "errors": ["geometri: kenarlar kesişiyor (yaklaşık 30.711000, 36.904000)"] }],
    "warnings": [{ "index": 0, "message": "yükseklik değerleri atıldı" }], "warning_count": 1
  }
}
```

### Doğrulama ve güvenlik

- **`name`:** 1–190 karakter; boşsa `Bölge-XXXX` üretilir.
- **`geometry`:** yalnız Polygon ya da MultiPolygon. Halkalar kapalı ve en az 4 noktalı olmalı, toplamda en çok 10 000 nokta.
- **Diğer alanlar:** `area_m2` sıfır ya da pozitif; `tags` en çok 20 etiket; `style` yalnız yukarıdaki alanlar; `meta` en çok 8 KB. `meta.shape` verilirse geometriyle tutarlı bir daire olmalı (yukarıda).
- **Türetilen alanlar:** sınır kutusu ve merkez, veritabanı tetikleyicilerinde geometriden hesaplanır; istemciden alınmaz.
- **Başka sitelerden istek:** yazma uçları yalnız JSON gövde kabul eder. Bu yüzden başka bir site basit bir form isteğiyle yazamaz, tarayıcı önce CORS ön isteği yapar ve API buna izin vermez. Ayrıca `Origin` başlığı sitenin adresiyle uyuşmayan ya da `Sec-Fetch-Site: cross-site` taşıyan yazma istekleri `403` ile reddedilir. curl gibi başlık göndermeyen istemciler etkilenmez.
- **Bölge sınırı:** `MAX_ZONES` denetimi ve ekleme adlandırılmış bir veritabanı kilidi altında yapılır. Aynı anda gelen istekler sınırı aşamaz. Toplu eklemeler tek işlemde yazılır: ya hepsi yazılır ya hiçbiri.
- **Sorgular:** hepsi parametreli. Beklenmeyen hatalar günlüğe yazılır, ayrıntısı yalnız `APP_DEBUG` açıkken istemciye gider.
- **Arayüz:** dışarıdan gelen her metni kaçışlayarak basar.
- **Hesaplar:** yukarıdaki [Hesaplar](#hesaplar) bölümüne bak: Argon2id, yalnız özeti saklanan oturum belirteci, HttpOnly/SameSite çerez, hesap kilidi ve hız sınırı.
- **Sahiplik:** okuma ve yazma koşulları tek yerde (`Auth\Access`) üretilir; bkz. [Bölge sahipliği](#bölge-sahipliği).
- **Paylaşım bağlantıları:** imzalı, süreli ve iptal edilebilir; bkz. [Salt okunur paylaşım bağlantısı](#salt-okunur-paylaşım-bağlantısı).
- **API anahtarları:** yalnız özeti saklanır, kapsamlıdır, anahtarla hesap işlemi yapılamaz; bkz. [API anahtarları](#api-anahtarları).
- **Hız sınırı:** veritabanından önce IP tavanı, sonra anahtar, hesap ya da IP başına genel sınır; bkz. [Hız sınırı ve istek günlüğü](#hız-sınırı-ve-istek-günlüğü).

## Yapı

```text
pafta/
├─ openapi.yaml       API tanımı (OpenAPI 3.1); public/openapi.json ondan üretilir, /belgeler onu gösterir
├─ public/            web kökü: index.php (ön denetleyici), assets/css, assets/js, assets/fonts
├─ src/               Pafta\ ad alanı
│  ├─ Config.php      ortam değişkenleri ve .env
│  ├─ Router.php      yönlendirici, 404/405, hata yakalama
│  ├─ Http/           JSON yanıt, gövde okuma, IP başına hız sınırı, kaynak denetimi
│  ├─ Geo/            küresel alan ve çevre, çokgen geçerliliği (kesişme), kutu ve nokta ayrıştırma
│  ├─ Zones/          doğrulama, GeoJSON/KML içe aktarma, dışa aktarma ve CSV alan raporu, kilitli kayıt
│  ├─ Auth/           hesaplar, oturum, API anahtarları, okuma/yazma yetkisi (Access)
│  ├─ Share/          imzalı paylaşım belirteci
│  └─ Controllers/    Home, Zone, Import, Export, Place, Auth, Share
├─ views/             home.php arayüz, paylasim.php salt okunur paylaşım sayfası
├─ database/          schema.sql (tekrar çalıştırılabilir), seed.sql
├─ docs/sorunlar.md   bilinen sorunlar ve test eksikleri
├─ tests/             PHPUnit
└─ CHANGELOG.md       sürüm geçmişi
```

PHP 8.2+ (`pdo_mysql`, isteğe bağlı `curl`), Composer ve MariaDB 10.6+ gerekir.

```bash
git clone https://github.com/AliZafer0/pafta.git
cd pafta
composer install
cp .env.example .env                 # veritabanı bilgilerini doldur

mariadb -e "CREATE DATABASE pafta CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
mariadb pafta < database/schema.sql
mariadb pafta < database/seed.sql    # isteğe bağlı: iki örnek bölge

composer serve                       # http://127.0.0.1:8000
composer test                        # PHPUnit

# Veritabanlı uçtan uca testler (boş, şeması yüklenmiş bir veritabanı ister; zones tablosunu boşaltır)
PAFTA_TEST_DSN="mysql:host=127.0.0.1;dbname=pafta_test;charset=utf8mb4" PAFTA_TEST_USER=root PAFTA_TEST_PASS=... composer test
```

Veritabanlı testlerden `tests/Integration/MekanKarsilastirmaTest.php`, nokta, görünüm kutusu ve kesişim sorgularının yanıtlarını PHP'de bağımsız yazılmış bir başvuru hesabıyla karşılaştırır. Girdi tohumlu rastgele 30 bölge (dışbükey, delikli, çok parçalı, birbiriyle örtüşen), 280 nokta, 60 kutu ve 40 sorgu çokgenidir. Başvuru hesabı içerme için ışın atma, ortak alan için Sutherland–Hodgman kırpması kullanır. Ortak alan payları küresel alanla düzlemsel hesap arasında binde birkaç farkla örtüşür.


Üretimde web kökü **`public/`** olmalı; `src/`, `views/`, `vendor/` ve `.env` dışarıdan erişilemez kalır. Apache için:

```apache
DocumentRoot /srv/pafta/public
<Directory /srv/pafta/public>
    AllowOverride None
    Require all granted
    FallbackResource /index.php
</Directory>
# OpenStreetMap karoları Referer ister; "same-origin" ya da "no-referrer" kullanma.
Header always set Referrer-Policy "strict-origin-when-cross-origin"
# Önerilen içerik güvenlik politikası. Leaflet, Leaflet.draw ve Turf public/assets/vendor/ altından aynı kökenden
# sunulur; dış betik kaynağı yok. (Leaflet stil özniteliklerini kullandığı için style-src'de 'unsafe-inline' gerekir.)
Header always set Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://tile.openstreetmap.org https://tile.opentopomap.org https://tiles.maps.eox.at; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'"
```

| Ayar | Varsayılan | Açıklama |
| --- | --- | --- |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` | `127.0.0.1`, `3306`, `pafta` | Veritabanı bağlantısı |
| `DB_DSN` | | Tam PDO bağlantı dizesi (verilirse yukarıdakiler yok sayılır) |
| `APP_DEBUG` | `false` | Hata ayrıntılarını API yanıtlarında göster |
| `NOMINATIM_USER_AGENT` | `Pafta/0.1 (+repo adresi)` | Nominatim'e kendini tanıtan ad ve iletişim adresi |
| `NOMINATIM_COUNTRIES` | `tr` | Aramanın sınırlandığı ülke kodları |
| `GOOGLE_MAPS_API_KEY` | | Tanımlıysa Google Places araması da açılır |
| `CACHE_DIR` | sistem geçici dizini | Arama önbelleği ve hız sınırı sayaçları |
| `MAX_ZONES` | `0` (sınırsız) | Saklanabilecek en çok bölge |
| `IMPORT_MAX_BYTES` | `2000000` | İçe aktarılan dosyanın en büyük boyutu (bayt). PHP `post_max_size` bundan küçük olmamalı |
| `DEMO_NOTICE` | | Sayfanın üstünde gösterilecek not |

GitHub Actions her gönderimde PHP 8.2, 8.3 ve 8.4'te testleri çalıştırır; şemayı da MariaDB 10.11'de iki kez yükleyip dener.

## Emek

- Kod **[MIT](LICENSE)** lisanslıdır; dilediğin gibi kullan, değiştir, paylaş.
- Hata, öneri ya da yeni bir fikir için [Issues](https://github.com/AliZafer0/pafta/issues) açık.
- **Harita karoları:** [OpenStreetMap](https://www.openstreetmap.org/copyright) (© OpenStreetMap katkıcıları, ODbL). [Karo kuralı](https://operations.osmfoundation.org/policies/tiles/) gereği sayfa atıf gösterir ve `Referer` gönderilmesine izin verir. Yoğun kullanımda kendi karo sunucunu ya da ticari bir sağlayıcıyı kullan.
- **Adres arama:** [Nominatim](https://operations.osmfoundation.org/policies/nominatim/). Kurallar gereği uygulama kendini tanıtır, saniyede en çok bir istek atar, sonuçları bir gün önbellekte tutar ve yazarken arama yapmaz.
- **Yazı tipi:** [Barlow](https://github.com/jpt/barlow) (SIL Open Font License 1.1), sunucudan sunulur; tarayıcı Google'a istek atmaz.
- **Kütüphaneler:** [Leaflet](https://leafletjs.com) 1.9.4 (BSD-2), [Leaflet.draw](https://github.com/Leaflet/Leaflet.draw) 1.0.4 (MIT), [Turf.js](https://turfjs.org) 7.1.0 (MIT); sürümü sabit ve bütünlük karmalı (SRI) yüklenir. [vlucas/phpdotenv](https://github.com/vlucas/phpdotenv) (BSD-3).

<div align="center">
<br>
<sub>parsel parsel çizildi</sub>
</div>

<!--
   ┌───────────────────────────┐
   │  S  ·  A  ·  Y  ·  E      │
   │  Sahne Atölye Yapı Emek   │
   └───────────────────────────┘
-->
