<?php
/** @var \Pafta\Docs\ApiBelgesi $belge */
$e = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$asset = static function (string $path): string {
    $file = dirname(__DIR__) . '/public' . $path;
    return $path . (is_file($file) ? '?v=' . substr(md5((string) filemtime($file) . filesize($file)), 0, 8) : '');
};
$md = [\Pafta\Docs\ApiBelgesi::class, 'md'];
$bilgi = $belge->bilgi();
$gruplar = $belge->gruplar();
$kimlikMetni = [
    'yok' => 'Girişsiz de olur',
    'gerekli' => 'Oturum ya da API anahtarı',
    'oturum' => 'Yalnız tarayıcı oturumu',
];
$capa = static fn (string $s): string => 'islem-' . preg_replace('/[^A-Za-z0-9_-]/', '-', $s);
?><!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <title>API belgeleri · Pafta</title>
  <meta name="description" content="Pafta HTTP API'si: bölgeler, sorgular, içe ve dışa aktarma, paylaşım, hesap ve API anahtarları. Örnek istekler ve deneme.">
  <meta name="theme-color" content="#eef0ea">
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect x='3' y='3' width='26' height='26' rx='2' fill='%23eef0ea' stroke='%231f2a2e' stroke-width='2'/%3E%3Cpath d='M8 22 13 9l11 5-4 10z' fill='%231d4e89' fill-opacity='.25' stroke='%231d4e89' stroke-width='2' stroke-linejoin='round'/%3E%3C/svg%3E">
  <link rel="stylesheet" href="<?= $asset('/assets/css/fonts.css') ?>">
  <link rel="stylesheet" href="<?= $asset('/assets/css/belgeler.css') ?>">
  <link rel="alternate" type="application/json" href="/openapi.json" title="OpenAPI belgesi">
</head>
<body>
  <a class="atla" href="#icerik">İçeriğe geç</a>
  <header class="ust">
    <a class="marka" href="/">Pafta</a>
    <span class="rozet">API <?= $e((string) ($bilgi['version'] ?? '')) ?></span>
    <nav class="ust-baglanti" aria-label="Bağlantılar">
      <a href="/">Harita</a>
      <a href="<?= $asset('/openapi.json') ?>" download="pafta-openapi.json">openapi.json</a>
      <a href="https://github.com/AliZafer0/pafta/blob/main/openapi.yaml" rel="noopener">Kaynak</a>
    </nav>
  </header>
  <div class="yerlesim">
    <nav class="icindekiler" aria-label="İşlemler">
      <details open data-icindekiler>
      <summary>İşlemler</summary>
      <a href="#giris" class="bolum-baglanti">Giriş</a>
      <?php foreach ($gruplar as $g): ?>
        <p class="grup-adi"><?= $e($g['ad']) ?></p>
        <ul>
          <?php foreach ($g['islemler'] as $i): ?>
            <li><a href="#<?= $e($capa($i['kimlik'])) ?>"><span class="yontem y-<?= $e(strtolower($i['yontem'])) ?>"><?= $e($i['yontem']) ?></span> <?= $e($i['ozet']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
      </details>
    </nav>
    <main id="icerik" tabindex="-1">
      <section id="giris" class="giris">
        <h1><?= $e((string) ($bilgi['title'] ?? 'API')) ?></h1>
        <p class="ozet"><?= $e((string) ($bilgi['summary'] ?? '')) ?></p>
        <div class="metin"><?= $md((string) ($bilgi['description'] ?? '')) ?></div>
        <p class="sunucu">Örneklerdeki adres: <code><?= $e($belge->sunucu()) ?></code>. Anahtar yerine <code>pft_…</code> yazıldı; kendi anahtarını harita sayfasındaki hesap menüsünden alırsın.</p>
      </section>

      <?php foreach ($gruplar as $g): ?>
        <section class="grup" aria-labelledby="grup-<?= $e($capa($g['ad'])) ?>">
          <h2 id="grup-<?= $e($capa($g['ad'])) ?>"><?= $e($g['ad']) ?></h2>
          <?php if ($g['aciklama'] !== ''): ?><p class="grup-aciklama"><?= $e($g['aciklama']) ?></p><?php endif; ?>

          <?php foreach ($g['islemler'] as $i): ?>
            <?php $kimlik = $capa($i['kimlik']); ?>
            <article class="islem" id="<?= $e($kimlik) ?>" aria-labelledby="<?= $e($kimlik) ?>-baslik">
              <h3 id="<?= $e($kimlik) ?>-baslik">
                <span class="yontem y-<?= $e(strtolower($i['yontem'])) ?>"><?= $e($i['yontem']) ?></span>
                <code class="yol"><?= $e($i['yol']) ?></code>
                <span class="islem-ozet"><?= $e($i['ozet']) ?></span>
              </h3>
              <p class="kimlik k-<?= $e($i['kimlikDogrulama']) ?>"><?= $e($kimlikMetni[$i['kimlikDogrulama']] ?? '') ?></p>
              <?php if ($i['aciklama'] !== ''): ?><div class="metin"><?= $md($i['aciklama']) ?></div><?php endif; ?>

              <?php if ($i['parametreler'] !== []): ?>
                <h4>Parametreler</h4>
                <div class="tablo-kap" tabindex="0"><table>
                  <thead><tr><th scope="col">Ad</th><th scope="col">Yer</th><th scope="col">Tür</th><th scope="col">Açıklama</th></tr></thead>
                  <tbody>
                  <?php foreach ($i['parametreler'] as $p): ?>
                    <tr>
                      <th scope="row"><code><?= $e((string) $p['name']) ?></code><?php if (!empty($p['required'])): ?> <span class="zorunlu" title="zorunlu">*</span><?php endif; ?></th>
                      <td><?= $e(['path' => 'yol', 'query' => 'sorgu', 'header' => 'başlık', 'cookie' => 'çerez'][$p['in'] ?? ''] ?? (string) ($p['in'] ?? '')) ?></td>
                      <td><code><?= $e($belge->semaAdi($p['schema'] ?? null)) ?></code></td>
                      <td><?= $md((string) ($p['description'] ?? '')) ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table></div>
              <?php endif; ?>

              <?php if ($i['govde'] !== null): ?>
                <?php $tur = \Pafta\Docs\ApiBelgesi::govdeTuru($i['govde']); $sema = $i['govde']['content'][$tur]['schema'] ?? null; $alanlar = $belge->alanlar($sema); ?>
                <h4>İstek gövdesi <code class="tur"><?= $e($tur) ?></code><?php if ($sema !== null): ?> <code class="sema"><?= $e($belge->semaAdi($sema)) ?></code><?php endif; ?></h4>
                <?php if ($alanlar !== []): ?>
                  <div class="tablo-kap" tabindex="0"><table>
                    <thead><tr><th scope="col">Alan</th><th scope="col">Tür</th><th scope="col">Açıklama</th></tr></thead>
                    <tbody>
                    <?php foreach ($alanlar as $a): ?>
                      <tr>
                        <th scope="row"><code><?= $e($a['ad']) ?></code><?php if ($a['zorunlu']): ?> <span class="zorunlu" title="zorunlu">*</span><?php endif; ?></th>
                        <td><code><?= $e($a['tur']) ?></code></td>
                        <td><?= $md($a['aciklama']) ?></td>
                      </tr>
                    <?php endforeach; ?>
                    </tbody>
                  </table></div>
                <?php endif; ?>
              <?php endif; ?>

              <h4>Yanıtlar</h4>
              <ul class="yanitlar">
                <?php foreach ($i['yanitlar'] as $y): ?>
                  <li>
                    <span class="kod k<?= $e(substr($y['kod'], 0, 1)) ?>"><?= $e($y['kod']) ?></span>
                    <span class="yanit-metin"><?= $md($y['aciklama']) ?></span>
                    <?php if ($y['sema'] !== null && $y['sema'] !== 'string'): ?><code class="sema"><?= $e($y['sema']) ?></code><?php endif; ?>
                  </li>
                <?php endforeach; ?>
              </ul>

              <?php if ($i['api']): ?>
                <div class="ornekler" data-ornek>
                  <div class="sekmeler" role="tablist" aria-label="Örnek istek">
                    <button type="button" role="tab" id="<?= $e($kimlik) ?>-s-curl" aria-controls="<?= $e($kimlik) ?>-curl" aria-selected="true">curl</button>
                    <button type="button" role="tab" id="<?= $e($kimlik) ?>-s-fetch" aria-controls="<?= $e($kimlik) ?>-fetch" aria-selected="false" tabindex="-1">fetch</button>
                  </div>
                  <div class="ornek" role="tabpanel" id="<?= $e($kimlik) ?>-curl" aria-labelledby="<?= $e($kimlik) ?>-s-curl">
                    <pre tabindex="0"><code><?= $e($belge->curl($i)) ?></code></pre>
                    <button type="button" class="kopyala" hidden>Kopyala</button>
                  </div>
                  <div class="ornek" role="tabpanel" id="<?= $e($kimlik) ?>-fetch" aria-labelledby="<?= $e($kimlik) ?>-s-fetch" hidden>
                    <pre tabindex="0"><code><?= $e($belge->fetch($i)) ?></code></pre>
                    <button type="button" class="kopyala" hidden>Kopyala</button>
                  </div>
                </div>

                <?php if ($i['yontem'] === 'GET'): ?>
                  <form class="dene" data-dene data-yol="<?= $e($i['yol']) ?>" hidden>
                    <h4>Dene</h4>
                    <p class="not">İstek bu siteye, tarayıcının oturumuyla gider: girişliysen kendi bölgelerin de görünür. Yalnız okuma (GET).</p>
                    <?php foreach ($i['parametreler'] as $p): if (!in_array($p['in'] ?? '', ['path', 'query'], true)) { continue; } $deger = $belge->parametreOrnegi($p); ?>
                      <label>
                        <span><code><?= $e((string) $p['name']) ?></code><?php if (!empty($p['required'])): ?> <span class="zorunlu">*</span><?php endif; ?></span>
                        <input name="<?= $e((string) $p['name']) ?>" data-yer="<?= $e((string) $p['in']) ?>" value="<?= ($p['in'] ?? '') === 'path' || !empty($p['required']) ? $e($deger) : '' ?>" placeholder="<?= $e($deger) ?>" <?= !empty($p['required']) ? 'required' : '' ?> autocomplete="off" spellcheck="false">
                      </label>
                    <?php endforeach; ?>
                    <button type="submit" class="gonder">Gönder</button>
                    <div class="sonuc" aria-live="polite" hidden>
                      <p class="durum"></p>
                      <pre tabindex="0"><code></code></pre>
                    </div>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
      <footer class="alt">
        <p><?= $e((string) ($bilgi['title'] ?? '')) ?> <?= $e((string) ($bilgi['version'] ?? '')) ?> · <?= $e((string) ($bilgi['license']['name'] ?? '')) ?> lisanslı · Bu sayfa <code>openapi.yaml</code>'dan üretilir.</p>
      </footer>
    </main>
  </div>
  <script src="<?= $asset('/assets/js/belgeler.js') ?>" defer></script>
</body>
</html>
