<?php
/** @var string $shareToken biçimi denetlenmiş belirteç; geçersizse boş */
$e = static fn (?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$asset = static function (string $path): string {
    $file = dirname(__DIR__) . '/public' . $path;
    return $path . (is_file($file) ? '?v=' . substr(md5((string) filemtime($file) . filesize($file)), 0, 8) : '');
};
?><!doctype html>
<html lang="tr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <meta name="referrer" content="no-referrer">
  <meta name="robots" content="noindex, nofollow">
  <title>Paylaşılan bölge · Pafta</title>
  <meta name="theme-color" content="#eef0ea">
  <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect x='3' y='3' width='26' height='26' rx='2' fill='%23eef0ea' stroke='%231f2a2e' stroke-width='2'/%3E%3Cpath d='M8 22 13 9l11 5-4 10z' fill='%231d4e89' fill-opacity='.25' stroke='%231d4e89' stroke-width='2' stroke-linejoin='round'/%3E%3C/svg%3E">
  <link rel="stylesheet" href="<?= $asset('/assets/css/fonts.css') ?>">
  <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous">
  <link rel="stylesheet" href="<?= $asset('/assets/css/paylasim.css') ?>">
</head>
<body data-paylasim="<?= $e($shareToken) ?>">
  <header class="ust">
    <a class="marka" href="/">Pafta</a>
    <span class="rozet">Salt okunur paylaşım</span>
  </header>
  <main class="sahne">
    <div id="harita" class="harita" role="region" aria-label="Paylaşılan bölgenin haritası"></div>
    <section class="kart" id="kart" aria-live="polite">
      <p class="yukleniyor">Bölge yükleniyor…</p>
    </section>
  </main>
  <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
  <script src="<?= $asset('/assets/js/altlik.js') ?>"></script>
  <script src="<?= $asset('/assets/js/paylasim.js') ?>"></script>
</body>
</html>
