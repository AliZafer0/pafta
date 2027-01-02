<?php

declare(strict_types=1);

// PHPUnit JUnit çıktısındaki başarısız testleri GitHub uyarısı (annotation) olarak yazar.
// İş günlüğü oturum ister; uyarılar ise çalıştırma sayfasında ve API'de herkese açıktır.
// Kullanım: php .github/junit-ozet.php build/junit.xml

$yol = $argv[1] ?? '';
if (!is_file($yol)) {
    fwrite(STDERR, "JUnit dosyası yok: $yol\n");
    exit(0);
}
$kac = static fn (string $s): string => str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], $s);
$kacOz = static fn (string $s): string => str_replace([',', ':'], ['%2C', '%3A'], $kac($s));
$xml = simplexml_load_file($yol);
$sayi = 0;
foreach ($xml->xpath('//testcase[failure or error]') ?: [] as $tc) {
    $hata = $tc->failure ?? $tc->error;
    $ad = (string) $tc['class'] . '::' . (string) $tc['name'];
    $dosya = str_replace(getcwd() . '/', '', (string) $tc['file']);
    $ileti = mb_substr(trim((string) $hata), 0, 3000);
    printf("::error file=%s,line=%d,title=%s::%s\n", $kacOz($dosya), (int) $tc['line'], $kacOz($ad), $kac($ileti));
    $sayi++;
}
fwrite(STDERR, "$sayi başarısız test uyarı olarak yazıldı\n");
