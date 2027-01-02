# Sorun listesi

v0.1.0 kod incelemesinde bulunanlar (7 Aralık 2026). Her madde düzeltildiğinde işaretlenir ve CHANGELOG'a yazılır. Yeni bir sorun bulursan [Issues](https://github.com/AliZafer0/pafta/issues) üzerinden de bildirebilirsin.

Önem: **yüksek** veri doğruluğunu ya da güvenliği etkiler · **orta** kenar durumda yanlış davranış · **düşük** temizlik ya da iyileştirme.

## Hatalar ve riskler

- [x] **yüksek · Alan istemciden geliyor.** _(Düzeltildi, 2027-01: ekleme, güncelleme ve içe aktarmada alan `ZoneInput` içinde `Geo\Area` ile hesaplanır, istemcinin değeri yok sayılır; raporlar da geometriden hesaplar. Sunucu yarıçapı Turf 7 ile aynı yapıldı (6 371 008,8 m); önceden içe aktarılanlar %0,22 büyüktü. Geçmiş kayıtlar: `bin/alan-denetimi`. Bkz. docs/ALAN-HESABI.md.)_ `area_m2` tarayıcıda Turf.js ile hesaplanıp API'ye gönderiliyor; sunucu geometriyle karşılaştırmıyor. API'ye doğrudan yazan biri geometriyle uyuşmayan bir alan kaydedebilir. Çözüm: alanı sunucuda küresel formülle hesaplamak ve istemcinin değerini yok saymak ya da yalnız denetlemek.
- [x] **orta · Geçersiz çokgenler kabul ediliyor.** _(Düzeltildi, 2027-01: `Geo\Validity` ekleme ve güncellemede de uygulanır (422). Arayüz çokgen çizerken kesişmeyi zaten engelliyor (`allowIntersection: false`); gerçek tarayıcı testi kendini kesen çizimin kaydedilmediğini denetler.)_ Kendini kesen halka ve bütün noktaları aynı olan (alanı sıfır) halka doğrulamadan geçiyor. Çözüm: tetikleyicide `ST_IsValid` denetimi ve 422 yanıtı.
- [x] **orta · Bölge sınırında yarış.** _(Düzeltildi: `ZoneStore`, adlandırılmış kilit.)_ `MAX_ZONES` denetimi önce sayıp sonra ekliyor; aynı anda gelen isteklerde sınır birkaç kayıt aşılabilir. Çözüm: sayma ve eklemeyi tek işlemde, satır kilidiyle yapmak.
- [x] **orta · Dizi biçimli sorgu parametresi.** _(Düzeltildi, 2027-01: `Router` dizi, geçersiz UTF-8 ya da denetim karakteri içeren sorgu parametresini işleyiciden önce `400 invalid_parameter` ile reddeder; Nominatim'e "Array" aranmaz.)_ `?q[]=x` gibi bir istek `ZoneController::index` ve `PlaceController::search` içinde dizi → metin dönüşümü uyarısı üretir. Geçersiz UTF-8'de `preg_replace` null döner, `trim(null)` kullanımdan kalkma uyarısı verir. Çözüm: parametreyi metin değilse 400 ile reddetmek.
- [x] **düşük · Toplu silmede hız sınırı.** _(Çözüldü: istek başına yazma hakkına ek olarak `delete-records` kovası kayıt başına sayar, dakikada 500.)_ `DELETE /api/v1/zones?ids=…` 100 kaydı tek yazma hakkıyla siler. Sayaç istek başına değil kayıt başına artmalı.
- [ ] **düşük · HEAD yanıtı gövde taşıyor.** HEAD istekleri GET işleyicisine gidiyor ve gövde de gönderiliyor.
- [ ] **düşük · Yol parametresi çözümü.** Yol eşleştirmeden önce `rawurldecode` ediliyor; `%2F` içeren bir parametre başka bir yola düşebilir. Bugün kimlikler yalnız sayı olduğu için etkisi yok.

- [x] **düşük · Delik konumu denetlenmiyor.** _(Düzeltildi, 2027-01: dışarıdaki delik, iç içe delikler ve üst üste binen MultiPolygon parçaları reddedilir; gölün içindeki ada geçerli.)_ `Geo\Validity` kesişmeleri buluyor, ama dış halkanın tamamen dışında kalan bir deliği ya da iç içe geçmiş delikleri yakalamıyor.

- [ ] **düşük · Leaflet.draw 2018'den beri bakımsız.** Güvenlik ilanı yok; kalma kararı ve geçiş seçenekleri docs/LEAFLET-DRAW.md.

## Bilinen sınırlar (yol haritasında)

- [ ] Harita en yeni 1000 bölgeyle yükleniyor; görünen alana göre yükleme yok (Faz 02).
- [ ] Yazma uçlarında kimlik doğrulama yok; demo bilinçli olarak herkese açık (Faz 04).
- [ ] İçe aktarma arayüzü, KML ve seçimi dışa aktarma yok (Faz 01). GeoJSON içe aktarma API'si eklendi.

## Test eksikleri

- [ ] `PlaceController` için test yok _(kısmen: geçersiz parametre reddi `Integration/AlanGecerlilikApiTest` ve tarayıcı testinde; Nominatim yanıtı sınanmıyor)_. `ZoneController`'ın okuma uçları (görünüm, nokta, kesişim) veritabanlı testlerde ve rastgele girdiyle başvuru hesabına karşı sınanıyor (`tests/Integration`).
- [ ] Tetikleyicilerin ürettiği `bbox` ve `centroid` değerleri CI'da yalnız sayıyla denetleniyor; değerin kendisi de karşılaştırılmalı.
