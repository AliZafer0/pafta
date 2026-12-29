<?php

declare(strict_types=1);

namespace Pafta\Docs;

/**
 * public/openapi.json'u belge sayfası için hazırlar: $ref çözme, işlemleri etiketlere göre gruplama,
 * şema özeti, açıklamalar için küçük bir Markdown alt kümesi ve örnek istekler (curl, fetch).
 *
 * Çıktıdaki her metin kaçışlıdır; belge güvenilmeyen girdi gibi ele alınır.
 */
final class ApiBelgesi
{
    private const YONTEMLER = ['get', 'post', 'put', 'patch', 'delete'];

    /** @param array<string, mixed> $belge */
    private function __construct(private readonly array $belge)
    {
    }

    public static function dosyadan(string $yol): self
    {
        $json = @file_get_contents($yol);
        $belge = $json === false ? null : json_decode($json, true, 128);
        if (!is_array($belge) || !is_array($belge['paths'] ?? null)) {
            throw new \RuntimeException('openapi.json okunamadı: bin/openapi-json ile üret');
        }
        return new self($belge);
    }

    /** @param array<string, mixed> $belge */
    public static function diziden(array $belge): self
    {
        return new self($belge);
    }

    /** @return array<string, mixed> */
    public function bilgi(): array
    {
        return is_array($this->belge['info'] ?? null) ? $this->belge['info'] : [];
    }

    /** Örneklerde kullanılacak sunucu adresi (ilk sunucu, sondaki / olmadan). */
    public function sunucu(): string
    {
        $url = (string) ($this->belge['servers'][0]['url'] ?? '');
        return rtrim($url, '/');
    }

    /** Yerel bir $ref'i (#/components/...) çözer; zincirleri izler, döngüde durur. */
    public function coz(mixed $dugum, int $derinlik = 0): mixed
    {
        while (is_array($dugum) && isset($dugum['$ref']) && is_string($dugum['$ref']) && $derinlik++ < 16) {
            $ref = $dugum['$ref'];
            if (!str_starts_with($ref, '#/')) {
                return [];
            }
            $hedef = $this->belge;
            foreach (explode('/', substr($ref, 2)) as $parca) {
                $parca = str_replace(['~1', '~0'], ['/', '~'], $parca);
                if (!is_array($hedef) || !array_key_exists($parca, $hedef)) {
                    return [];
                }
                $hedef = $hedef[$parca];
            }
            $dugum = $hedef;
        }
        return $dugum;
    }

    /** $ref'in son parçası (şema adı); ref değilse null. */
    public static function refAdi(mixed $dugum): ?string
    {
        if (is_array($dugum) && isset($dugum['$ref']) && is_string($dugum['$ref'])) {
            $p = strrpos($dugum['$ref'], '/');
            return $p === false ? $dugum['$ref'] : substr($dugum['$ref'], $p + 1);
        }
        return null;
    }

    /**
     * Etiket sırasıyla işlemler. Bir işlem yalnız ilk etiketinin altında görünür.
     *
     * @return list<array{ad: string, aciklama: string, islemler: list<array<string, mixed>>}>
     */
    public function gruplar(): array
    {
        $gruplar = [];
        foreach ($this->belge['tags'] ?? [] as $t) {
            if (is_array($t) && is_string($t['name'] ?? null)) {
                $gruplar[$t['name']] = ['ad' => $t['name'], 'aciklama' => (string) ($t['description'] ?? ''), 'islemler' => []];
            }
        }
        foreach ($this->belge['paths'] as $yol => $oge) {
            if (!is_array($oge)) {
                continue;
            }
            $ortak = is_array($oge['parameters'] ?? null) ? $oge['parameters'] : [];
            foreach (self::YONTEMLER as $y) {
                $islem = $oge[$y] ?? null;
                if (!is_array($islem)) {
                    continue;
                }
                $etiket = (string) ($islem['tags'][0] ?? 'Diğer');
                $gruplar[$etiket] ??= ['ad' => $etiket, 'aciklama' => '', 'islemler' => []];
                $gruplar[$etiket]['islemler'][] = $this->islem((string) $yol, $y, $islem, $ortak);
            }
        }
        return array_values(array_filter($gruplar, static fn (array $g): bool => $g['islemler'] !== []));
    }

    /**
     * @param array<string, mixed> $islem
     * @param list<mixed> $ortak yol düzeyindeki parametreler
     * @return array<string, mixed>
     */
    private function islem(string $yol, string $yontem, array $islem, array $ortak): array
    {
        $parametreler = [];
        foreach ([...$ortak, ...($islem['parameters'] ?? [])] as $p) {
            $p = $this->coz($p);
            if (is_array($p) && is_string($p['name'] ?? null)) {
                $parametreler[($p['in'] ?? '') . ':' . $p['name']] = $p; // işlemdeki, yoldakini ezer
            }
        }
        $govde = $this->coz($islem['requestBody'] ?? null);
        $yanitlar = [];
        foreach ($islem['responses'] ?? [] as $kod => $yanit) {
            $ad = self::refAdi($yanit);
            $yanit = $this->coz($yanit);
            $icerik = is_array($yanit['content'] ?? null) ? $yanit['content'] : [];
            $tur = array_key_first($icerik);
            $sema = $tur !== null ? ($icerik[$tur]['schema'] ?? null) : null;
            $yanitlar[] = [
                'kod' => (string) $kod,
                'aciklama' => (string) ($yanit['description'] ?? ''),
                'tur' => $tur,
                'sema' => $sema !== null ? $this->semaAdi($sema) : null,
                'ad' => $ad,
            ];
        }
        $guvenlik = $islem['security'] ?? $this->belge['security'] ?? [];
        return [
            'kimlik' => (string) ($islem['operationId'] ?? ($yontem . $yol)),
            'yontem' => strtoupper($yontem),
            'yol' => $yol,
            'ozet' => (string) ($islem['summary'] ?? ''),
            'aciklama' => (string) ($islem['description'] ?? ''),
            'parametreler' => array_values($parametreler),
            'govde' => is_array($govde) && $govde !== [] ? $govde : null,
            'yanitlar' => $yanitlar,
            'kimlikDogrulama' => self::kimlikDogrulama(is_array($guvenlik) ? $guvenlik : []),
            'api' => str_starts_with($yol, '/api/'),
        ];
    }

    /**
     * Güvenlik gereksinimi: 'yok' (girişsiz de olur), 'gerekli' (oturum ya da anahtar şart), 'oturum' (yalnız oturum).
     *
     * @param list<mixed> $guvenlik
     */
    private static function kimlikDogrulama(array $guvenlik): string
    {
        $adlar = [];
        foreach ($guvenlik as $g) {
            if ($g === [] || $g === (object) []) {
                return 'yok';
            }
            if (is_array($g)) {
                array_push($adlar, ...array_keys($g));
            }
        }
        if ($adlar === []) {
            return 'yok';
        }
        return $adlar === ['oturum'] ? 'oturum' : 'gerekli';
    }

    /** Şemanın kısa adı: Bolge, Bolge[], string, Polygon | MultiPolygon … */
    public function semaAdi(mixed $sema, int $derinlik = 0): string
    {
        if ($derinlik > 4) {
            return '…';
        }
        if (($ad = self::refAdi($sema)) !== null) {
            return $ad;
        }
        if (!is_array($sema)) {
            return 'herhangi';
        }
        if (is_array($sema['allOf'] ?? null)) {
            // allOf: adlı şemalar (+ satır içi ek alanlar) — "Hata" yeter, ek alanlar açıklamada
            $adlar = array_values(array_filter(array_map(static fn ($s) => self::refAdi($s), $sema['allOf'])));
            return $adlar === [] ? 'nesne' : implode(' & ', $adlar);
        }
        foreach (['oneOf' => ' | ', 'anyOf' => ' | '] as $k => $ayrac) {
            if (is_array($sema[$k] ?? null)) {
                return implode($ayrac, array_map(fn ($s) => $this->semaAdi($s, $derinlik + 1), $sema[$k]));
            }
        }
        $tur = $sema['type'] ?? null;
        if (is_array($tur)) {
            $tur = implode(' | ', $tur);
        }
        if ($tur === 'array') {
            return $this->semaAdi($sema['items'] ?? null, $derinlik + 1) . '[]';
        }
        if (isset($sema['enum']) && is_array($sema['enum'])) {
            return implode(' | ', array_map(static fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE), $sema['enum']));
        }
        return is_string($tur) ? $tur . (isset($sema['format']) ? ' (' . $sema['format'] . ')' : '') : 'nesne';
    }

    /**
     * Şema ağacı: nesnenin alanları (ad, tür, zorunlu, açıklama), bir düzey $ref içine girerek.
     *
     * @return list<array{ad: string, tur: string, zorunlu: bool, aciklama: string}>
     */
    public function alanlar(mixed $sema): array
    {
        $sema = $this->coz($sema);
        if (!is_array($sema)) {
            return [];
        }
        $ozellikler = [];
        $zorunlu = [];
        foreach ([$sema, ...array_map(fn ($s) => $this->coz($s), $sema['allOf'] ?? [])] as $parca) {
            if (is_array($parca)) {
                $ozellikler += is_array($parca['properties'] ?? null) ? $parca['properties'] : [];
                $zorunlu = [...$zorunlu, ...(is_array($parca['required'] ?? null) ? $parca['required'] : [])];
            }
        }
        $out = [];
        foreach ($ozellikler as $ad => $o) {
            $cozulu = $this->coz($o);
            $out[] = [
                'ad' => (string) $ad,
                'tur' => $this->semaAdi($o),
                'zorunlu' => in_array($ad, $zorunlu, true),
                'aciklama' => (string) ((is_array($o) ? ($o['description'] ?? null) : null) ?? (is_array($cozulu) ? ($cozulu['description'] ?? '') : '')),
            ];
        }
        return $out;
    }

    /** İstek gövdesinin örneği (example ya da ilk examples değeri); yoksa null. */
    public function govdeOrnegi(?array $govde): mixed
    {
        $icerik = is_array($govde['content'] ?? null) ? $govde['content'] : [];
        $tur = array_key_first($icerik);
        if ($tur === null) {
            return null;
        }
        $m = $icerik[$tur];
        if (array_key_exists('example', $m)) {
            return $m['example'];
        }
        if (is_array($m['examples'] ?? null) && $m['examples'] !== []) {
            $ilk = $this->coz(reset($m['examples']));
            return is_array($ilk) && array_key_exists('value', $ilk) ? $ilk['value'] : null;
        }
        $sema = $this->coz($m['schema'] ?? null);
        return is_array($sema) && array_key_exists('example', $sema) ? $sema['example'] : null;
    }

    /** Gövdenin içerik türü (application/json, multipart/form-data …). */
    public static function govdeTuru(?array $govde): ?string
    {
        $icerik = is_array($govde['content'] ?? null) ? $govde['content'] : [];
        $tur = array_key_first($icerik);
        return $tur === null ? null : (string) $tur;
    }

    /** Parametrenin örnek değeri: example, şemanın example'ı, enum'un ilki ya da türe göre. */
    public function parametreOrnegi(array $p): ?string
    {
        $sema = $this->coz($p['schema'] ?? []);
        $deger = $p['example'] ?? (is_array($sema) ? ($sema['example'] ?? $sema['default'] ?? ($sema['enum'][0] ?? null)) : null);
        if ($deger === null && ($p['in'] ?? '') === 'path') {
            $deger = (is_array($sema) && ($sema['type'] ?? '') === 'integer') ? 1 : 'ornek';
        }
        if ($deger === null) {
            return null;
        }
        return is_bool($deger) ? ($deger ? 'true' : 'false') : (is_scalar($deger) ? (string) $deger : null);
    }

    /** Örnek adres: yol parametreleri doldurulmuş, zorunlu ve örnekli sorgu parametreleriyle. */
    public function ornekAdres(array $islem): string
    {
        $yol = $islem['yol'];
        $sorgu = [];
        foreach ($islem['parametreler'] as $p) {
            $deger = $this->parametreOrnegi($p);
            if (($p['in'] ?? '') === 'path') {
                $yol = str_replace('{' . $p['name'] . '}', rawurlencode((string) $deger), $yol);
            } elseif (($p['in'] ?? '') === 'query' && $deger !== null && ($p['required'] ?? false)) {
                $sorgu[$p['name']] = $deger;
            }
        }
        // İsteğe bağlı parametrelerden yalnız ilk örneklisi: ötekiler çoğu zaman birbirinin yerine kullanılır (bbox / point).
        foreach ($islem['parametreler'] as $p) {
            if (($p['in'] ?? '') === 'query' && !($p['required'] ?? false) && isset($p['example'])) {
                $sorgu[$p['name']] = (string) $this->parametreOrnegi($p);
                break;
            }
        }
        // Virgül ve iki nokta okunur kalsın (bbox=30.5,36.8,…): adreste ayırıcı anlamı yok, kodlamak gerekmez.
        $parcalar = [];
        foreach ($sorgu as $ad => $deger) {
            $parcalar[] = rawurlencode((string) $ad) . '=' . str_replace(['%2C', '%3A'], [',', ':'], rawurlencode($deger));
        }
        return $yol . ($parcalar === [] ? '' : '?' . implode('&', $parcalar));
    }

    /** POSIX kabuğu için tek tırnaklı dizge. */
    public static function kabuk(string $s): string
    {
        return "'" . str_replace("'", "'\\''", $s) . "'";
    }

    /** curl örneği. */
    public function curl(array $islem): string
    {
        $satirlar = ['curl -sS' . ($islem['yontem'] === 'GET' ? '' : ' -X ' . $islem['yontem']) . ' ' . self::kabuk($this->sunucu() . $this->ornekAdres($islem))];
        if ($islem['kimlikDogrulama'] === 'gerekli') {
            $satirlar[] = '-H ' . self::kabuk('Authorization: Bearer pft_…');
        } elseif ($islem['kimlikDogrulama'] === 'oturum') {
            $satirlar[] = '-b ' . self::kabuk('pafta_oturum=…') . '   # yalnız tarayıcı oturumuyla';
        }
        $tur = self::govdeTuru($islem['govde']);
        if ($tur === 'application/json') {
            $ornek = $this->govdeOrnegi($islem['govde']);
            $satirlar[] = '-H ' . self::kabuk('Content-Type: application/json');
            $satirlar[] = '-d ' . self::kabuk((string) json_encode($ornek ?? new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } elseif ($tur === 'multipart/form-data') {
            $satirlar[] = '-F ' . self::kabuk('file=@bolgeler.geojson');
        } elseif ($tur !== null) {
            $dosya = match (true) {
                str_contains($tur, 'geo+json') => 'bolgeler.geojson',
                str_contains($tur, 'kml') => 'bolgeler.kml',
                default => 'dosya',
            };
            $satirlar[] = '-H ' . self::kabuk('Content-Type: ' . $tur);
            $satirlar[] = '--data-binary ' . self::kabuk('@' . $dosya);
        }
        return implode(" \\\n  ", $satirlar);
    }

    /** Tarayıcıda (aynı siteden) fetch örneği. */
    public function fetch(array $islem): string
    {
        $secenek = [];
        if ($islem['yontem'] !== 'GET') {
            $secenek[] = "method: '" . $islem['yontem'] . "'";
        }
        $tur = self::govdeTuru($islem['govde']);
        if ($tur === 'application/json') {
            $ornek = $this->govdeOrnegi($islem['govde']);
            $secenek[] = "headers: { 'Content-Type': 'application/json' }";
            $secenek[] = 'body: JSON.stringify(' . json_encode($ornek ?? new \stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ')';
        } elseif ($tur === 'multipart/form-data') {
            $secenek[] = 'body: form // new FormData(); form.append(\'file\', dosya)';
        } elseif ($tur !== null) {
            $secenek[] = "headers: { 'Content-Type': '" . addcslashes($tur, "'\\") . "' }";
            $secenek[] = 'body: dosya // <input type="file"> ile seçilen File';
        }
        $adres = json_encode($this->ornekAdres($islem), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $adres = "'" . str_replace("'", "\\'", substr((string) $adres, 1, -1)) . "'";
        $cagri = $secenek === [] ? "fetch($adres)" : "fetch($adres, {\n  " . implode(",\n  ", $secenek) . ",\n})";
        $okuma = str_contains((string) ($islem['yanitlar'][0]['tur'] ?? ''), 'json') ? "\nconst veri = await yanit.json();" : "\nconst metin = await yanit.text();";
        return "const yanit = await $cagri;$okuma";
    }

    /**
     * Açıklamalar için Markdown alt kümesi: paragraf, "- " listesi, `kod`, **kalın**, [metin](https://…).
     * Önce her şey kaçışlanır; yalnız bu biçimler etikete çevrilir.
     */
    public static function md(string $metin): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $satirIci = static function (string $s) use ($e): string {
            $parcalar = preg_split('/(`[^`]+`)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            $out = '';
            foreach ($parcalar as $i => $p) {
                if ($i % 2 === 1) {
                    $out .= '<code>' . $e(substr($p, 1, -1)) . '</code>';
                    continue;
                }
                $p = $e($p);
                $p = (string) preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $p);
                $p = (string) preg_replace('#\[([^\]]+)\]\((https://[^\s()"<>]+)\)#', '<a href="$2" rel="noopener">$1</a>', $p);
                $out .= $p;
            }
            return $out;
        };
        $html = '';
        foreach (preg_split('/\n\s*\n/', trim($metin)) ?: [] as $blok) {
            $satirlar = explode("\n", $blok);
            $paragraf = [];
            $liste = [];
            $bosalt = static function () use (&$paragraf, &$liste, &$html, $satirIci): void {
                if ($paragraf !== []) {
                    $html .= '<p>' . $satirIci(implode(' ', $paragraf)) . '</p>';
                    $paragraf = [];
                }
                if ($liste !== []) {
                    $html .= '<ul>' . implode('', array_map(static fn ($l) => '<li>' . $satirIci($l) . '</li>', $liste)) . '</ul>';
                    $liste = [];
                }
            };
            foreach ($satirlar as $s) {
                $s = trim($s);
                if (str_starts_with($s, '- ')) {
                    if ($paragraf !== []) {
                        $p = $paragraf;
                        $paragraf = [];
                        $html .= '<p>' . $satirIci(implode(' ', $p)) . '</p>';
                    }
                    $liste[] = substr($s, 2);
                } elseif ($liste !== [] && $s !== '') {
                    $liste[count($liste) - 1] .= ' ' . $s; // liste maddesinin devamı
                } else {
                    $paragraf[] = $s;
                }
            }
            $bosalt();
        }
        return $html;
    }
}
