# Alan, çevre ve geometri kuralları

Bu belge Pafta'nın bir bölgenin alanını nasıl hesapladığını, hangi geometrileri kabul ettiğini ve istemci ile sunucu
arasında ne kadar fark beklenmesi gerektiğini anlatır.

## Alan nerede hesaplanır

**Her zaman sunucuda, geometriden.** `POST /api/v1/zones`, `PUT /api/v1/zones/{id}` ve içe aktarma (GeoJSON, KML)
aynı yoldan geçer: `Zones\ZoneInput` geometriyi doğrular, `Geo\Area` alanı hesaplar. İstemcinin gönderdiği `area_m2`
yok sayılır (eski istemciler hata almasın diye reddedilmez). Geometri değişmeyen güncellemede alan değişmez.

Raporlar (CSV alan raporu, `X-Pafta-Total-Area-M2` toplamı, GeoJSON ve KML dışa aktarımındaki `area_m2`) da alanı
geometriden hesaplar (`Zones\Export::area`); kayıttaki değere güvenmez. Böylece satırlar, toplam ve dosyalar aynı
değeri verir.

2027-01 öncesinde tekil ekleme ve güncellemede alan istemciden geliyordu. Geçmiş kayıtları denetlemek için
`php bin/alan-denetimi` (salt okunur; `--json`, `--duzeltme-sql`). Düzeltme SQL'i yalnız yazdırılır, önce bir
kopyada denenmelidir.

## Formül ve birimler

| | |
|---|---|
| Model | Küre, yarıçap **R = 6 371 008,8 m** (IUGG ortalama yarıçapı) |
| Alan | Chamberlain & Duquette (JPL, 2007) küresel çokgen alanı; delikler düşülür, halka yönü önemsizdir |
| Çevre | Haversine, aynı yarıçap (`Geo\Length`) |
| Birim | m² (API), arayüzde m² / ha / km²; CSV'de ayrıca dönüm (1 000 m²) |
| Kayıt hassasiyeti | 0,01 m² (`ZoneInput::AREA_DECIMALS`) |
| Koordinat | GeoJSON sırası `[boylam, enlem]`, WGS 84 derece; olduğu gibi saklanır. Arayüz 7 ondalık yazar (≈ 1,1 cm). Üçüncü değer (yükseklik) kabul edilir, hesapta kullanılmaz |

Arayüz Turf.js 7.1 `area()` ve `length()` kullanır; ikisi de aynı formül ve aynı yarıçapla çalışır. Turf 6 ve
öncesi WGS 84 büyük yarı eksenini (6 378 137 m) kullanıyordu; o yarıçap alanı **%0,22 büyük** verir. Sunucu
2027-01'e kadar bu eski yarıçapla hesaplıyordu: içe aktarılan bölgeler çizilenlerden %0,22 büyük görünüyordu.
`bin/alan-denetimi` bu izi ayrıca bildirir ("eski yarıçap izi").

### Küre ile elipsoit farkı

Küresel hesap, WGS 84 elipsoidi üzerindeki alandan enleme göre sapar. Küçük bir bölge için yerel oran
R² / (M·N) (M: meridyen, N: dik kesit eğrilik yarıçapı):

| Enlem | 0° | 36° | 39° | 42° | 60° |
|---|---|---|---|---|---|
| Küresel − elipsoit | +%0,45 | −%0,02 | −%0,08 | −%0,15 | −%0,56 |

Türkiye enlemlerinde (36°–42°) küresel alan elipsoit alanından en çok ~%0,15 küçüktür. Kadastro hassasiyeti gereken işlerde resmî ölçüm esas alınmalıdır; Pafta'nın alanı planlama ve
karşılaştırma içindir.

## İstemci ile sunucu farkı

Aynı formül ve yarıçap kullanıldığından fark yalnız kayan nokta sırasından ve 0,01 m² yuvarlamasındandır.
`tests/tarayici/calistir.mjs` gerçek tarayıcıda 60 rastgele geometride (−70°…70° enlem, ~11 m … ~110 km, delikli)
Turf alanını sunucunun kaydettiğiyle karşılaştırır: mutlak fark ≤ 0,006 m², en büyük göreli fark ~4·10⁻⁵ (yalnız
~100 m²'lik çok küçük geometrilerde, yuvarlamadan).

## Geometri kuralları

Kabul edilen: GeoJSON `Polygon` ve `MultiPolygon`. Reddedilen (422, `validation_failed`, `details` içinde neden):

- başka tür (`Point`, `LineString`, `GeometryCollection`…)
- boylam −180…180, enlem −90…90 dışı; sayı olmayan koordinat
- açık halka (ilk ve son nokta aynı değil), dörtten az nokta, üçten az farklı nokta
- sıfır alanlı halka (bütün noktalar bir doğru üzerinde)
- kendini kesen ya da üst üste binen kenarlar (papyon, geri dönüş); farklı halkaların tek noktada değmesi serbest
- dış halkanın dışında kalan delik, iç içe delikler
- MultiPolygon'da bir çokgenin ötekinin dolu kısmında olması (gölün içindeki ada geçerlidir)

Sınırlar: geometri başına 10 000 nokta, içe aktarmada dosya başına 100 000 nokta (ayrıntı README).

Denetim PHP'de yapılır (`Geo\Validity`; MariaDB 10.11'de `ST_IsValid` yok). Kenarlar ızgaraya dağıtılır; 10 000
noktalık geometri milisaniyeler içinde denetlenir.
