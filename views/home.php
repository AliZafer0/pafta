<?php
/** @var bool $googleEnabled */
/** @var string|null $demoNotice */
$e = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
// Önbellek kırıcı: dosya değişince adresi de değişir (CDN eski sürümü vermesin).
$asset = static function (string $path): string {
    $file = dirname(__DIR__) . '/public' . $path;
    return $path . (is_file($file) ? '?v=' . substr(md5((string) filemtime($file) . filesize($file)), 0, 8) : '');
};
?><!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <title>Pafta · Harita üzerinde bölge çiz</title>
  <meta name="description" content="Harita üzerinde bölge çiz, alanını ölç, GeoJSON olarak sakla.">
  <meta name="theme-color" content="#eef0ea">
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect x='3' y='3' width='26' height='26' rx='2' fill='%23eef0ea' stroke='%231f2a2e' stroke-width='2'/%3E%3Cpath d='M8 22 13 9l11 5-4 10z' fill='%231d4e89' fill-opacity='.25' stroke='%231d4e89' stroke-width='2' stroke-linejoin='round'/%3E%3C/svg%3E">
  <link rel="preload" href="/assets/fonts/barlow-400-latin.woff2" as="font" type="font/woff2" crossorigin>
  <link rel="stylesheet" href="<?= $asset('/assets/css/fonts.css') ?>">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous">
  <link rel="stylesheet" href="https://unpkg.com/leaflet-draw@1.0.4/dist/leaflet.draw.css" integrity="sha384-NZLkVuBRMEeB4VeZz27WwTRvlhec30biQ8Xx7zG7JJnkvEKRg5qi6BNbEXo9ydwv" crossorigin="anonymous">
  <link rel="stylesheet" href="<?= $asset('/assets/css/app.css') ?>">
</head>
<body>
  <svg width="0" height="0" style="position:absolute" aria-hidden="true">
    <symbol id="i-polygon" viewBox="0 0 24 24"><path d="M5 18 8 5l11 4-3 10z"/><circle cx="5" cy="18" r="1.6"/><circle cx="8" cy="5" r="1.6"/><circle cx="19" cy="9" r="1.6"/><circle cx="16" cy="19" r="1.6"/></symbol>
    <symbol id="i-rect" viewBox="0 0 24 24"><rect x="4" y="6" width="16" height="12" rx="1"/></symbol>
    <symbol id="i-circle" viewBox="0 0 24 24"><circle cx="12" cy="12" r="7.5"/><path d="M12 12h7.5"/><circle cx="12" cy="12" r="1.2"/></symbol>
    <symbol id="i-corridor" viewBox="0 0 24 24"><path d="M3 18c4-1 5-7 9-8s5-5 9-6" stroke-dasharray="2 2.5"/><path d="M3 14.5c3.5-1 4.5-6.5 8.5-7.5S16 2.5 19.5 1.5M4.5 21.5c4-1 5.5-7 9.5-8s5-4.5 8.5-5.5"/></symbol>
    <symbol id="i-buffer" viewBox="0 0 24 24"><path d="M8 8h8v8H8z"/><rect x="3.5" y="3.5" width="17" height="17" rx="5" stroke-dasharray="2.5 2.5"/></symbol>
    <symbol id="i-fit" viewBox="0 0 24 24"><path d="M4 9V4h5M20 9V4h-5M4 15v5h5M20 15v5h-5"/></symbol>
    <symbol id="i-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="6"/><path d="m20 20-4.5-4.5"/></symbol>
    <symbol id="i-download" viewBox="0 0 24 24"><path d="M12 4v11m0 0-4-4m4 4 4-4M5 19h14"/></symbol>
    <symbol id="i-upload" viewBox="0 0 24 24"><path d="M12 16V5m0 0-4 4m4-4 4 4M5 19h14"/></symbol>
    <symbol id="i-trash" viewBox="0 0 24 24"><path d="M5 7h14M10 7V5h4v2M7 7l1 12h8l1-12"/></symbol>
    <symbol id="i-copy" viewBox="0 0 24 24"><rect x="8" y="8" width="11" height="11" rx="1"/><path d="M5 15V5h10"/></symbol>
    <symbol id="i-overlap" viewBox="0 0 24 24"><rect x="3.5" y="5.5" width="11" height="11" rx="1"/><rect x="9.5" y="8.5" width="11" height="11" rx="1"/></symbol>
    <symbol id="i-close" viewBox="0 0 24 24"><path d="m6 6 12 12M18 6 6 18"/></symbol>
    <symbol id="i-ruler" viewBox="0 0 24 24"><path d="m3.5 15.5 12-12 5 5-12 12z"/><path d="m7.5 11.5 2 2M10 9l1.5 1.5M12.5 6.5l2 2M5 14l1.5 1.5"/></symbol>
    <symbol id="i-undo" viewBox="0 0 24 24"><path d="M9 14 4 9l5-5"/><path d="M4 9h10a6 6 0 0 1 0 12h-3"/></symbol>
    <symbol id="i-redo" viewBox="0 0 24 24"><path d="m15 14 5-5-5-5"/><path d="M20 9H10a6 6 0 0 0 0 12h3"/></symbol>
    <symbol id="i-user" viewBox="0 0 24 24"><circle cx="12" cy="8.5" r="3.8"/><path d="M4.5 20c.8-3.8 3.8-6 7.5-6s6.7 2.2 7.5 6"/></symbol>
    <symbol id="i-help" viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M9.6 9.5a2.5 2.5 0 1 1 3.4 2.3c-.6.3-1 .8-1 1.5v.4"/><circle cx="12" cy="16.8" r=".6"/></symbol>
  </svg>

  <a class="atla" href="#harita">Haritaya geç</a>
  <a class="atla" href="#liste-baslik">Bölge listesine geç</a>
  <header class="ust">
    <h1 class="gizli">Pafta: haritada bölge çiz, ölç ve sakla</h1>
    <a class="marka" href="/" aria-label="Pafta ana sayfa">Pafta</a>
    <label class="sehir">
      <span class="gizli">Şehre git</span>
      <select id="sehir" aria-label="Şehre git"></select>
    </label>
    <form class="arama" id="arama" role="search">
      <label for="arama-q" class="gizli">Adres ya da yer ara</label>
      <svg class="ik ikon" aria-hidden="true"><use href="#i-search"/></svg>
      <input id="arama-q" type="search" placeholder="Adres ya da yer ara" minlength="3" maxlength="200" autocomplete="off" required>
<?php if ($googleEnabled): ?>
      <select id="arama-kaynak" aria-label="Arama kaynağı"><option value="osm">OpenStreetMap</option><option value="google">Google</option></select>
<?php endif; ?>
      <button type="submit">Ara</button>
      <div class="sonuclar" id="arama-sonuc" hidden></div>
    </form>
    <button type="button" class="hesap-dugme" id="hesap-ac" aria-haspopup="dialog" aria-controls="hesap"><svg class="ik" aria-hidden="true"><use href="#i-user"/></svg><span id="hesap-etiket">Giriş</span></button>
    <button type="button" class="dugme-ikon" id="yardim-ac" aria-label="Kısayollar ve yardım" title="Kısayollar ve yardım"><svg class="ik" aria-hidden="true"><use href="#i-help"/></svg></button>
  </header>
<?php if ($demoNotice !== null): ?>
  <div role="region" aria-label="Demo notu"><p class="demo"><?= $e($demoNotice) ?></p></div>
<?php endif; ?>

  <main class="duzen">
    <section class="pafta" aria-label="Harita">
      <div class="cerceve" id="cerceve" aria-hidden="true">
        <div class="kenar ust-kenar" id="kenar-ust"></div>
        <div class="kenar sol-kenar" id="kenar-sol"></div>
      </div>
      <div id="harita" class="harita" role="region" aria-roledescription="harita" aria-label="Etkileşimli harita" aria-describedby="harita-klavye"></div>
      <p id="harita-klavye" class="gizli">Oklarla kaydır, artı ve eksiyle yakınlaştır. Çizerken ya da ölçerken haritanın ortasındaki nişangâh kullanılır: Boşluk nokta koyar, Enter bitirir, Geri silme son noktayı siler, Esc vazgeçer.</p>
      <p id="harita-duyuru" class="gizli" role="status" aria-live="polite"></p>

      <div class="araclar" role="toolbar" aria-label="Çizim araçları" aria-orientation="vertical">
        <button type="button" data-arac="cokgen" data-ipucu="Çokgen" data-kisayol="P" aria-label="Çokgen çiz (P)" title="Çokgen çiz (P)"><svg class="ik" aria-hidden="true"><use href="#i-polygon"/></svg></button>
        <button type="button" data-arac="dikdortgen" data-ipucu="Dikdörtgen" data-kisayol="R" aria-label="Dikdörtgen çiz (R)" title="Dikdörtgen çiz (R)"><svg class="ik" aria-hidden="true"><use href="#i-rect"/></svg></button>
        <button type="button" data-arac="daire" data-ipucu="Daire" data-kisayol="C" aria-label="Daire çiz (C)" title="Daire çiz (C)"><svg class="ik" aria-hidden="true"><use href="#i-circle"/></svg></button>
        <button type="button" data-arac="koridor" data-ipucu="Koridor" data-kisayol="K" aria-label="Koridor çiz: çizgi boyunca tampon (K)" title="Koridor çiz: çizgi boyunca tampon (K)"><svg class="ik" aria-hidden="true"><use href="#i-corridor"/></svg></button>
        <button type="button" data-arac="olc" data-ipucu="Mesafe ölç" data-kisayol="M" aria-pressed="false" aria-label="Mesafe ölç (M)" title="Mesafe ölç (M)"><svg class="ik" aria-hidden="true"><use href="#i-ruler"/></svg></button>
        <button type="button" data-arac="sigdir" data-ipucu="Hepsini göster" data-kisayol="F" aria-label="Bütün bölgeleri göster (F)" title="Bütün bölgeleri göster (F)"><svg class="ik" aria-hidden="true"><use href="#i-fit"/></svg></button>
        <button type="button" data-gecmis="geri" data-ipucu="Geri al" data-kisayol="Ctrl Z" aria-label="Geri al (Ctrl+Z)" title="Geri al (Ctrl+Z)" disabled><svg class="ik" aria-hidden="true"><use href="#i-undo"/></svg></button>
        <button type="button" data-gecmis="ileri" data-ipucu="Yinele" data-kisayol="Ctrl ⇧ Z" aria-label="Yinele (Ctrl+Shift+Z)" title="Yinele (Ctrl+Shift+Z)" disabled><svg class="ik" aria-hidden="true"><use href="#i-redo"/></svg></button>
      </div>
      <p class="ipucu" id="ipucu" role="status" aria-live="polite"></p>
      <div class="cizim-eylem" id="cizim-eylem" role="group" aria-label="Çizim eylemleri" hidden>
        <button type="button" data-cizim="sil">Son noktayı sil</button>
        <button type="button" data-cizim="bitir" class="ana">Bitir</button>
        <button type="button" data-cizim="vazgec">Vazgeç</button>
      </div>

      <div class="secili-ozet" id="secili-ozet" hidden>
        <span class="renk" id="secili-ozet-renk" aria-hidden="true"></span>
        <p><b id="secili-ozet-ad"></b> <span id="secili-ozet-alan"></span></p>
        <button type="button" id="secili-ozet-ac" aria-controls="secili">Ayrıntılar</button>
        <button type="button" class="kapat" data-secim-kaldir aria-label="Seçimi kaldır"><svg class="ik" aria-hidden="true"><use href="#i-close"/></svg></button>
      </div>
      <aside class="konum" id="konum" hidden aria-live="polite"></aside>
      <aside class="konum olcum" id="olcum" hidden aria-live="polite" aria-label="Mesafe ölçümü"></aside>

      <div class="antet" aria-label="Pafta künyesi">
        <div class="antet-ad">
          <span class="antet-etiket">Pafta</span>
          <strong id="antet-ad">Antalya</strong>
        </div>
        <svg class="kuzey" viewBox="0 0 24 32" aria-label="Kuzey yukarıda"><path d="M12 2 18 26 12 21 6 26z"/><text x="12" y="31" text-anchor="middle">K</text></svg>
        <dl class="antet-bilgi">
          <div><dt>Ölçek</dt><dd id="antet-olcek">–</dd></div>
          <div><dt>Bölge</dt><dd id="antet-sayi">0</dd></div>
          <div><dt>Toplam alan</dt><dd id="antet-alan">–</dd></div>
          <div><dt>Tarih</dt><dd id="antet-tarih"></dd></div>
        </dl>
      </div>
    </section>

    <aside class="yan" aria-label="Bölgeler">
      <section class="secili" id="secili" aria-labelledby="secili-baslik">
        <div class="bos" id="secili-bos">
          <h2 id="secili-baslik">Bir bölge seç ya da çiz</h2>
          <p>Harita üstündeki araç şeridiyle çokgen, dikdörtgen ya da daire çiz. Bölge kendiliğinden kaydedilir; seçince köşelerini (dairede merkezini ve yarıçapını) sürükleyerek düzenleyebilirsin.</p>
        </div>
        <div class="dolu" id="secili-dolu" hidden>
          <h2 class="gizli">Seçili bölge</h2>
          <div class="secili-bas">
            <label class="ad">
              <span class="gizli">Bölge adı</span>
              <input id="ad" type="text" maxlength="190" autocomplete="off" aria-label="Bölge adı">
            </label>
            <button type="button" class="dugme-ikon secim-kapat" id="secim-kaldir" aria-label="Seçimi kaldır (Esc)" title="Seçimi kaldır (Esc)"><svg class="ik" aria-hidden="true"><use href="#i-close"/></svg></button>
          </div>
          <p class="kayit-durum" id="kayit-durum" aria-live="polite"></p>
          <div class="sahiplik" id="sahiplik">
            <p id="sahiplik-metin"></p>
            <button type="button" class="kucuk" id="gorunurluk" hidden></button>
            <button type="button" class="kucuk" id="paylas" hidden aria-expanded="false" aria-controls="paylas-panel" title="Giriş yapmadan görülebilen salt okunur bağlantı">Paylaş</button>
          </div>
          <div class="paylas-panel" id="paylas-panel" hidden>
            <div class="paylas-satir">
              <label for="paylas-sure">Geçerlilik</label>
              <select id="paylas-sure">
                <option value="1">1 gün</option>
                <option value="7">7 gün</option>
                <option value="30" selected>30 gün</option>
                <option value="90">90 gün</option>
                <option value="365">1 yıl</option>
              </select>
              <button type="button" class="kucuk" id="paylas-uret">Bağlantı üret</button>
            </div>
            <div class="paylas-satir" id="paylas-sonuc" hidden>
              <input id="paylas-adres" type="text" readonly aria-label="Paylaşım bağlantısı" spellcheck="false">
              <button type="button" class="kucuk" id="paylas-kopyala">Kopyala</button>
            </div>
            <p class="paylas-not" id="paylas-durum"></p>
            <button type="button" class="kucuk tehlike" id="paylas-iptal" hidden>Bütün bağlantıları iptal et</button>
          </div>
          <div class="cakisma kesisim-sonuc" id="cakisma" role="alert" hidden></div>
          <h3 class="bolum-baslik" id="bolum-olcu">Ölçüler</h3>
          <dl class="olcu" aria-labelledby="bolum-olcu">
            <div><dt>Alan</dt><dd id="olcu-alan"></dd></div>
            <div><dt>Çevre</dt><dd id="olcu-cevre"></dd></div>
            <div class="genis daire-satir" id="olcu-daire" hidden><dt>Yarıçap</dt><dd><label class="yaricap"><input id="yaricap" type="number" min="0.5" max="1000000" step="any" inputmode="decimal" aria-label="Yarıçap (metre)"> m</label> <button type="button" class="kucuk" id="cokgene" title="Daireyi köşeleri sürüklenebilen 32 köşeli çokgene çevir">Çokgene çevir</button></dd></div>
            <div class="genis daire-satir" id="olcu-koridor" hidden><dt>Koridor genişliği</dt><dd><label class="yaricap"><input id="koridor-m" type="number" min="1" max="200000" step="any" inputmode="decimal" aria-label="Koridor genişliği (metre)"> m</label></dd></div>
            <div class="genis" id="olcu-kaynak" hidden><dt>Kaynak</dt><dd id="olcu-kaynak-dd"></dd></div>
            <div class="genis"><dt id="olcu-merkez-ad">Merkez</dt><dd><span id="olcu-merkez"></span> <button type="button" class="kucuk" id="merkez-kopyala" aria-label="Merkez koordinatını kopyala" title="Kopyala"><svg class="ik" aria-hidden="true"><use href="#i-copy"/></svg></button></dd></div>
          </dl>
          <fieldset class="stil">
            <legend class="bolum-baslik">Görünüm</legend>
            <div class="renkler" id="renkler" role="radiogroup" aria-label="Renk"></div>
            <label class="satir"><span>Dolgu</span><input id="stil-dolgu" type="range" min="0" max="0.8" step="0.05"></label>
            <label class="satir"><span>Çizgi</span>
              <select id="stil-cizgi">
                <option value="">Düz</option>
                <option value="6 6">Kesik</option>
                <option value="2 8">Noktalı</option>
                <option value="12 6 2 6">Uzun-kısa</option>
              </select>
            </label>
          </fieldset>
          <section class="bolum" aria-labelledby="bolum-cozum">
          <h3 class="bolum-baslik" id="bolum-cozum">Çözümleme</h3>
          <div class="kesisim">
            <button type="button" class="kucuk" id="kesisim-bul" title="Bu bölgeyle kesişen ya da ona değen bölgeleri bul (X)"><svg class="ik" aria-hidden="true"><use href="#i-overlap"/></svg> Kesişenleri bul</button>
            <div class="kesisim-sonuc" id="kesisim-sonuc" aria-live="polite" hidden></div>
          </div>
          <fieldset class="tampon">
            <legend><svg class="ik" aria-hidden="true"><use href="#i-buffer"/></svg> Tampon bölge</legend>
            <div class="tampon-satir">
              <label class="yaricap"><input id="tampon-m" type="number" min="0.1" max="100000" step="any" value="100" inputmode="decimal" aria-label="Tampon mesafesi (metre)"> m</label>
              <select id="tampon-yon" aria-label="Yön">
                <option value="dis">dışa</option>
                <option value="ic">içe</option>
              </select>
              <label class="kutu"><input id="tampon-halka" type="checkbox"> yalnız halka</label>
            </div>
            <button type="button" class="kucuk" id="tampon-olustur" title="Bu bölgenin çevresinde ya da içinde yeni bir bölge oluştur (B)">Tampon bölge oluştur</button>
            <p class="tampon-bilgi" id="tampon-bilgi" aria-live="polite"></p>
          </fieldset>
          </section>
          <h3 class="bolum-baslik" id="bolum-veri">Veri</h3>
          <details class="geojson">
            <summary>GeoJSON</summary>
            <pre id="geojson"></pre>
            <button type="button" class="kucuk" id="geojson-kopyala"><svg class="ik" aria-hidden="true"><use href="#i-copy"/></svg> Kopyala</button>
          </details>
          <div class="secili-son">
            <button type="button" class="sil" id="sil"><svg class="ik" aria-hidden="true"><use href="#i-trash"/></svg> Bölgeyi sil</button>
          </div>
        </div>
      </section>

      <section class="liste" aria-labelledby="liste-baslik">
        <div class="liste-ust">
          <h2 id="liste-baslik">Kayıtlı bölgeler <span id="liste-sayi" class="sayi"></span></h2>
          <div class="liste-dugme">
            <button type="button" class="kucuk" id="ice-aktar" title="GeoJSON ya da KML dosyasından bölge ekle (I); dosyayı sayfaya sürükleyip de bırakabilirsin"><svg class="ik" aria-hidden="true"><use href="#i-upload"/></svg> İçe aktar</button>
            <button type="button" class="kucuk" id="indir" title="Seçili bölgeyi, haritada görünenleri ya da hepsini GeoJSON, KML ya da alan raporu olarak indir (E)"><svg class="ik" aria-hidden="true"><use href="#i-download"/></svg> Dışa aktar</button>
          </div>
          <input type="file" id="dosya" accept=".geojson,.json,.kml,application/geo+json,application/json,application/vnd.google-earth.kml+xml" hidden>
        </div>
        <label class="liste-ara">
          <span class="gizli">Bölgelerde ara</span>
          <input id="liste-q" type="search" placeholder="Ada göre süz" autocomplete="off">
        </label>
        <p class="gizli" id="liste-duyuru" aria-live="polite"></p>
        <ol class="bolgeler" id="bolgeler" aria-busy="true"><li class="bos yukleniyor">Bölgeler yükleniyor…</li></ol>
        <nav class="sayfalar" id="sayfalar" aria-label="Sayfalar"></nav>
      </section>
    </aside>
  </main>

  <dialog id="sil-onay" aria-labelledby="sil-baslik">
    <form method="dialog">
      <h2 id="sil-baslik">Bölge silinsin mi?</h2>
      <p id="sil-metin"></p>
      <div class="pencere-dugme">
        <button value="iptal">Vazgeç</button>
        <button value="sil" class="tehlike" autofocus>Sil</button>
      </div>
    </form>
  </dialog>

  <dialog id="hesap" class="hesap" aria-labelledby="hesap-baslik">
    <form id="hesap-form" novalidate>
      <h2 id="hesap-baslik">Giriş yap</h2>
      <div class="hesap-kip" role="group" aria-label="Ne yapmak istiyorsun?">
        <button type="button" data-kip="giris" aria-pressed="true">Giriş yap</button>
        <button type="button" data-kip="kayit" aria-pressed="false">Hesap aç</button>
      </div>
      <label class="alan">Kullanıcı adı
        <input id="hesap-ad" name="username" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="32" required aria-describedby="hesap-ad-hata hesap-ad-not">
      </label>
      <p class="alan-not" id="hesap-ad-not" hidden>3–32 karakter: küçük harf, rakam ve . _ -</p>
      <p class="alan-hata" id="hesap-ad-hata" hidden></p>
      <label class="alan">Parola
        <input id="hesap-parola" name="password" type="password" autocomplete="current-password" maxlength="1024" required aria-describedby="hesap-parola-hata hesap-parola-not">
      </label>
      <p class="alan-not" id="hesap-parola-not" hidden>En az 10 karakter. Birkaç sözcükten oluşan uzun bir cümle hem güçlü hem akılda kalır.</p>
      <p class="alan-hata" id="hesap-parola-hata" hidden></p>
      <label class="hesap-goster"><input type="checkbox" id="hesap-goster"> Parolayı göster</label>
      <p class="aktar-hata" id="hesap-hata" role="alert" hidden></p>
      <p class="not">Hesap şimdilik yalnız seni tanıtır; bölgeler herkese açık kalır. Oturum bu tarayıcıda 30 gün açık kalır.</p>
      <div class="pencere-dugme">
        <button type="button" value="iptal" data-kapat>Vazgeç</button>
        <button type="submit" class="ana" id="hesap-gonder">Giriş yap</button>
      </div>
    </form>
    <div id="hesap-icerde" hidden>
      <h2>Hesap</h2>
      <p><b id="hesap-kim"></b> olarak giriş yaptın.</p>
      <section class="anahtarlar" aria-labelledby="anahtar-baslik">
        <h3 id="anahtar-baslik">API anahtarları</h3>
        <p class="alan-not">Betiklerden ve başka uygulamalardan bölgelerine erişmek için. İsteğe <code>Authorization: Bearer pft_…</code> başlığıyla ekle.</p>
        <ul id="anahtar-liste" class="anahtar-liste" aria-live="polite"></ul>
        <p id="anahtar-bos" class="alan-not" hidden>Henüz anahtarın yok.</p>
        <div class="anahtar-yeni">
          <label for="anahtar-ad">Ad</label>
          <input id="anahtar-ad" maxlength="60" placeholder="ör. yedekleme betiği" autocomplete="off">
          <label for="anahtar-kapsam">Kapsam</label>
          <select id="anahtar-kapsam"><option value="write">Okuma ve yazma</option><option value="read">Yalnız okuma</option></select>
          <label for="anahtar-sure">Süre</label>
          <select id="anahtar-sure"><option value="30">30 gün</option><option value="90" selected>90 gün</option><option value="365">1 yıl</option><option value="">Süresiz</option></select>
          <button type="button" id="anahtar-uret">Anahtar üret</button>
        </div>
        <div id="anahtar-yeni-sonuc" class="anahtar-sonuc" hidden>
          <p><b>Anahtar yalnız şimdi görünür.</b> Kopyalayıp güvenli bir yere koy; kaybedersen silip yenisini üret.</p>
          <div class="anahtar-kopya"><input id="anahtar-deger" readonly spellcheck="false" aria-label="Yeni API anahtarı"><button type="button" id="anahtar-kopyala">Kopyala</button></div>
        </div>
        <p class="aktar-hata" id="anahtar-hata" role="alert" hidden></p>
      </section>
      <p class="aktar-hata" id="hesap-cikis-hata" role="alert" hidden></p>
      <div class="pencere-dugme hesap-cikis">
        <button type="button" id="hesap-her-yerden" value="iptal">Bütün cihazlardan çık</button>
        <button type="button" id="hesap-cikis" value="iptal">Çıkış yap</button>
        <button type="button" class="ana" data-kapat>Kapat</button>
      </div>
    </div>
  </dialog>

  <dialog id="yardim" aria-labelledby="yardim-baslik">
    <form method="dialog">
      <h2 id="yardim-baslik">Pafta</h2>
      <p>Haritaya bölge çiz; alanı, çevresi ve merkezi hesaplanır, bölge kendiliğinden kaydedilir. Bir adres arayınca ya da haritada bir noktaya sağ tıklayınca (dokunmatikte uzun bas) o noktanın hangi bölgelerin içinde kaldığını görürsün.</p>
      <table class="kisayol">
        <tbody>
          <tr><td><kbd>P</kbd></td><td>Çokgen çiz (bitirmek için ilk noktaya tıkla)</td></tr>
          <tr><td><kbd>R</kbd></td><td>Dikdörtgen çiz</td></tr>
          <tr><td><kbd>C</kbd></td><td>Daire çiz: merkeze bas, sürükle. Seçince merkezi taşı, kenardaki tutamaçla yarıçapı değiştir ya da yarıçapı metre olarak yaz</td></tr>
          <tr><td><kbd>K</kbd></td><td>Koridor çiz: yolun, borunun, derenin çizgisini tıkla; çizgi boyunca verilen genişlikte bir bölge oluşur. Seçince genişliği değiştirebilirsin</td></tr>
          <tr><td><kbd>B</kbd></td><td>Seçili bölgenin tamponu: mesafeyi yaz, dışa ya da içe, istersen yalnız halka; önizlemeyi gör, <kbd>Enter</kbd> ile oluştur</td></tr>
          <tr><td><kbd>F</kbd></td><td>Bütün bölgeleri göster</td></tr>
          <tr><td><kbd>M</kbd></td><td>Mesafe ölç: noktaları tıkla; çift tık ya da <kbd>Enter</kbd> bitirir, <kbd>Backspace</kbd> son noktayı siler, <kbd>Esc</kbd> temizler</td></tr>
          <tr><td><kbd>I</kbd></td><td>GeoJSON ya da KML içe aktar (dosyayı sayfaya sürükleyip de bırakabilirsin)</td></tr>
          <tr><td><kbd>E</kbd></td><td>Dışa aktar: seçili bölge, haritada görünenler ya da hepsi (GeoJSON, KML, CSV alan raporu)</td></tr>
          <tr><td><kbd>X</kbd></td><td>Seçili bölgeyle kesişen bölgeler (ortak alanlar haritada taranır)</td></tr>
          <tr><td><kbd>N</kbd></td><td>Haritanın ortasındaki nokta hangi bölgelerin içinde?</td></tr>
          <tr><td><kbd>Delete</kbd></td><td>Seçili bölgeyi sil</td></tr>
          <tr><td><kbd>Ctrl</kbd> + <kbd>Z</kbd></td><td>Geri al: çizim, silme, köşe taşıma, ad ve stil (son 100 adım). Çokgen çizerken son köşeyi siler</td></tr>
          <tr><td><kbd>Ctrl</kbd> + <kbd>Shift</kbd> + <kbd>Z</kbd>, <kbd>Ctrl</kbd> + <kbd>Y</kbd></td><td>Yinele</td></tr>
          <tr><td><kbd>Esc</kbd></td><td>Çizimi bırak, seçimi kaldır</td></tr>
        </tbody>
      </table>
      <h3>Fare olmadan çizmek</h3>
      <p>Çizimi ya da ölçümü klavyeyle başlatınca (<kbd>P</kbd>, <kbd>R</kbd>, <kbd>C</kbd>, <kbd>K</kbd>, <kbd>M</kbd> ya da araç şeridinde <kbd>Enter</kbd>) haritanın ortasında bir nişangâh çıkar ve odak haritaya geçer.</p>
      <table class="kisayol">
        <tbody>
          <tr><td><kbd>←</kbd> <kbd>↑</kbd> <kbd>→</kbd> <kbd>↓</kbd></td><td>Haritayı kaydır (nişangâh ortada kalır); <kbd>+</kbd> <kbd>−</kbd> yakınlaştırır</td></tr>
          <tr><td><kbd>Boşluk</kbd></td><td>Nişangâhın altına nokta koy: çokgen ve koridorda köşe, dikdörtgende önce bir köşe sonra karşı köşe, dairede önce merkez sonra kenar</td></tr>
          <tr><td><kbd>Enter</kbd></td><td>Çokgeni, koridoru ya da ölçümü bitir</td></tr>
          <tr><td><kbd>Backspace</kbd></td><td>Son noktayı sil</td></tr>
        </tbody>
      </table>
      <p class="not">Araç şeridinde tek bir sekme durağı vardır; araçlar arasında oklarla, <kbd>Home</kbd> ve <kbd>End</kbd> ile gezilir. Sayfanın başındaki "Haritaya geç" ve "Bölge listesine geç" bağlantıları sekmeyle görünür.</p>
      <p class="not">Veriler <a href="/api/v1/zones">JSON API</a> üzerinden de okunabilir. Harita © <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> katkıcıları.</p>
      <div class="pencere-dugme"><button value="kapat" class="ana">Tamam</button></div>
    </form>
  </dialog>

  <dialog id="disa" class="disa" aria-labelledby="disa-baslik">
    <form method="dialog">
      <h2 id="disa-baslik">Dışa aktar</h2>
      <fieldset class="disa-secim">
        <legend>Hangi bölgeler?</legend>
        <label><input type="radio" name="kapsam" value="secili"> <span>Seçili bölge</span> <b id="disa-secili"></b></label>
        <label><input type="radio" name="kapsam" value="gorunen"> <span>Haritada görünenler</span> <b id="disa-gorunen"></b></label>
        <label><input type="radio" name="kapsam" value="suzulen"> <span>Listede süzülenler</span> <b id="disa-suzulen"></b></label>
        <label><input type="radio" name="kapsam" value="hepsi"> <span>Hepsi</span> <b id="disa-hepsi"></b></label>
      </fieldset>
      <fieldset class="disa-secim">
        <legend>Biçim</legend>
        <label><input type="radio" name="bicim" value="geojson" checked> <span>GeoJSON</span> <small>web haritaları, QGIS</small></label>
        <label><input type="radio" name="bicim" value="kml"> <span>KML</span> <small>Google Earth, Google Haritalarım</small></label>
        <label><input type="radio" name="bicim" value="csv-excel"> <span>Alan raporu</span> <small>Excel, Türkçe biçim</small></label>
        <label><input type="radio" name="bicim" value="csv"> <span>Alan raporu (CSV)</span> <small>standart, LibreOffice, betikler</small></label>
      </fieldset>
      <p class="aktar-not" id="disa-not"></p>
      <div class="pencere-dugme">
        <button value="iptal">Vazgeç</button>
        <button value="indir" id="disa-indir" class="ana">İndir</button>
      </div>
    </form>
  </dialog>

  <dialog id="aktar" class="aktar" aria-labelledby="aktar-baslik">
    <form method="dialog">
      <h2 id="aktar-baslik">İçe aktarma</h2>
      <p class="aktar-dosya" id="aktar-dosya"></p>
      <p class="aktar-ozet" id="aktar-ozet"></p>
      <p class="aktar-not" id="aktar-not"></p>
      <ol class="aktar-hatalar" id="aktar-hatalar" hidden></ol>
      <details class="aktar-uyarilar" id="aktar-uyarilar" hidden>
        <summary id="aktar-uyari-baslik"></summary>
        <ul id="aktar-uyari-liste"></ul>
      </details>
      <label class="aktar-atla" id="aktar-atla-kutu" hidden><input type="checkbox" id="aktar-atla"> Reddedilenleri atla, geçerlileri ekle</label>
      <p class="aktar-hata" id="aktar-hata" role="alert" hidden></p>
      <div class="pencere-dugme">
        <button value="iptal">Vazgeç</button>
        <button value="ekle" id="aktar-ekle" class="ana">Ekle</button>
      </div>
    </form>
  </dialog>

  <div class="birak" id="birak" hidden>
    <div class="birak-kutu">
      <svg class="ik" aria-hidden="true"><use href="#i-upload"/></svg>
      <strong>GeoJSON ya da KML dosyasını bırak</strong>
      <span>FeatureCollection, Feature ya da Polygon · en çok 2 MB ve 500 nesne · önce denetlenir, onaylamadan hiçbir şey yazılmaz</span>
    </div>
  </div>

  <div class="bildirim" id="bildirim" role="status" aria-live="polite" hidden></div>

  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
  <script src="https://unpkg.com/leaflet-draw@1.0.4/dist/leaflet.draw.js" integrity="sha384-JP5UPxIO2Tm2o79Fb0tGYMa44jkWar53aBoCbd8ah0+LcCDoohTIYr+zIXyfGIJN" crossorigin="anonymous"></script>
  <script src="https://unpkg.com/@turf/turf@7.1.0/turf.min.js" integrity="sha384-V2sTNoSKrI8N2u8kNbpZ2kJh54vI+OABRWz1t5/4m+fJuVeIoIkmILoRhQ/XRqrS" crossorigin="anonymous"></script>
  <script src="<?= $asset('/assets/js/altlik.js') ?>"></script>
  <script src="<?= $asset('/assets/js/app.js') ?>"></script>
</body>
</html>
