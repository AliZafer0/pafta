# Sorun listesi

v0.1.0 kod incelemesinde bulunanlar (7 Aralık 2026). Her madde düzeltildiğinde işaretlenir ve CHANGELOG'a yazılır. Yeni bir sorun bulursan [Issues](https://github.com/AliZafer0/pafta/issues) üzerinden de bildirebilirsin.

Önem: **yüksek** veri doğruluğunu ya da güvenliği etkiler · **orta** kenar durumda yanlış davranış · **düşük** temizlik ya da iyileştirme.

## Hatalar ve riskler

- [ ] **yüksek · Alan istemciden geliyor.** `area_m2` tarayıcıda Turf.js ile hesaplanıp API'ye gönderiliyor; sunucu geometriyle karşılaştırmıyor. API'ye doğrudan yazan biri geometriyle uyuşmayan bir alan kaydedebilir. Çözüm: alanı sunucuda küresel formülle hesaplamak ve istemcinin değerini yok saymak ya da yalnız denetlemek.
- [ ] **orta · Geçersiz çokgenler kabul ediliyor.** Kendini kesen halka ve bütün noktaları aynı olan (alanı sıfır) halka doğrulamadan geçiyor. Çözüm: tetikleyicide `ST_IsValid` denetimi ve 422 yanıtı.
- [ ] **orta · Bölge sınırında yarış.** `MAX_ZONES` denetimi önce sayıp sonra ekliyor; aynı anda gelen isteklerde sınır birkaç kayıt aşılabilir. Çözüm: sayma ve eklemeyi tek işlemde, satır kilidiyle yapmak.
- [ ] **orta · Dizi biçimli sorgu parametresi.** `?q[]=x` gibi bir istek `ZoneController::index` ve `PlaceController::search` içinde dizi → metin dönüşümü uyarısı üretir. Geçersiz UTF-8'de `preg_replace` null döner, `trim(null)` kullanımdan kalkma uyarısı verir. Çözüm: parametreyi metin değilse 400 ile reddetmek.
- [ ] **düşük · Toplu silmede hız sınırı.** `DELETE /api/v1/zones?ids=…` 100 kaydı tek yazma hakkıyla siler. Sayaç istek başına değil kayıt başına artmalı.
- [ ] **düşük · HEAD yanıtı gövde taşıyor.** HEAD istekleri GET işleyicisine gidiyor ve gövde de gönderiliyor.
- [ ] **düşük · Yol parametresi çözümü.** Yol eşleştirmeden önce `rawurldecode` ediliyor; `%2F` içeren bir parametre başka bir yola düşebilir. Bugün kimlikler yalnız sayı olduğu için etkisi yok.

## Bilinen sınırlar (yol haritasında)

- [ ] Harita en yeni 1000 bölgeyle yükleniyor; görünen alana göre yükleme yok (Faz 02).
- [ ] Yazma uçlarında kimlik doğrulama yok; demo bilinçli olarak herkese açık (Faz 04).
- [ ] İçe aktarma (GeoJSON, KML) ve seçimi dışa aktarma yok (Faz 01).

## Test eksikleri

- [ ] `ZoneController` ve `PlaceController` için test yok. Veritabanlı tümleşik testler (CI'daki MariaDB servisiyle) eklenmeli.
- [ ] Tetikleyicilerin ürettiği `bbox` ve `centroid` değerleri CI'da yalnız sayıyla denetleniyor; değerin kendisi de karşılaştırılmalı.
