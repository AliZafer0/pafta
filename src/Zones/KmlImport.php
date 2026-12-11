<?php

declare(strict_types=1);

namespace Pafta\Zones;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * KML belgesini GeoJSON FeatureCollection'a çevirir; denetim ve kayıt planı GeoJsonImport'ta yapılır.
 *
 * Güvenlik: DOCTYPE ve varlık (entity) tanımı içeren belgeler hiç ayrıştırılmaz (XXE, "milyar kahkaha").
 * Ayrıştırıcı ağa çıkmaz (LIBXML_NONET), varlık yerine koymaz. KMZ (sıkıştırılmış KML) desteklenmez.
 *
 * Eşleme:
 * - her Placemark bir nesnedir; ad `name`, açıklama `description`, ExtendedData (Data ve SimpleData) özelliklere,
 *   Placemark'ın `id` niteliği nesne `id`'sine gider.
 * - Polygon → Polygon, birden çok Polygon içeren MultiGeometry → MultiPolygon. Point, LineString vb. olduğu gibi
 *   bırakılır, GeoJsonImport reddeder (raporda görünür).
 * - içinde bulunduğu Folder adları etiket olur.
 * - stil: Placemark içindeki Style ya da styleUrl'in gösterdiği Style/StyleMap (normal). KML renkleri aabbggrr'dir.
 */
final class KmlImport
{
    /** Belgenin tamamını geçersiz kılan hata (yoksa null). */
    public ?string $fatal = null;
    /** @var array<string, mixed> */
    public array $geojson = [];
    /** @var list<array{index: int|null, message: string}> Çeviri sırasında oluşan uyarılar */
    public array $warnings = [];

    private DOMXPath $xp;
    /** @var array<string, DOMElement> */
    private array $styles = [];
    /** @var array<string, string> StyleMap kimliği → normal stilin adresi */
    private array $styleMaps = [];

    public static function convert(string $xml): self
    {
        $k = new self();
        $k->read($xml);
        return $k;
    }

    private function read(string $xml): void
    {
        // Ayrıştırmadan önce: DTD ya da varlık tanımı olan belgeyi hiç açma.
        if (preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml)) {
            $this->fatal = 'DOCTYPE ya da ENTITY içeren KML kabul edilmez';
            return;
        }
        if (str_starts_with($xml, "PK\x03\x04")) {
            $this->fatal = 'KMZ desteklenmiyor; arşivi açıp içindeki doc.kml dosyasını yükle';
            return;
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || $doc->documentElement === null || $doc->doctype !== null) {
            $this->fatal = 'KML okunamadı: geçerli bir XML değil';
            return;
        }
        if ($doc->documentElement->localName !== 'kml') {
            $this->fatal = 'KML belgesi değil: kök öğe <kml> olmalı';
            return;
        }
        $this->xp = new DOMXPath($doc);

        foreach ($this->all('//*[local-name()="Style"][@id]') as $s) {
            $this->styles[$s->getAttribute('id')] = $s;
        }
        foreach ($this->all('//*[local-name()="StyleMap"][@id]') as $m) {
            foreach ($this->children($m, 'Pair') as $pair) {
                if (trim($this->text($pair, 'key') ?? '') === 'normal') {
                    $url = $this->text($pair, 'styleUrl');
                    if ($url !== null) {
                        $this->styleMaps[$m->getAttribute('id')] = trim($url);
                    }
                }
            }
        }

        $features = [];
        foreach ($this->all('//*[local-name()="Placemark"]') as $i => $pm) {
            $features[] = $this->placemark($i, $pm);
            if (count($features) > GeoJsonImport::MAX_FEATURES) {
                break; // Sayı sınırını GeoJsonImport bildirir; fazlasını çevirmeye gerek yok.
            }
        }
        $this->geojson = ['type' => 'FeatureCollection', 'features' => $features];
    }

    /** @return array<string, mixed> */
    private function placemark(int $i, DOMElement $pm): array
    {
        $props = [];
        $name = $this->text($pm, 'name');
        if ($name !== null && trim($name) !== '') {
            $props['name'] = trim($name);
        }
        $desc = $this->text($pm, 'description');
        if ($desc !== null && trim($desc) !== '') {
            $props['description'] = mb_substr(trim($desc), 0, 2000);
        }
        foreach ($this->all('./*[local-name()="ExtendedData"]//*[local-name()="Data"][@name]', $pm) as $d) {
            $props[$d->getAttribute('name')] = trim($this->text($d, 'value') ?? '');
        }
        foreach ($this->all('./*[local-name()="ExtendedData"]//*[local-name()="SimpleData"][@name]', $pm) as $d) {
            $props[$d->getAttribute('name')] = trim($d->textContent);
        }

        $tags = [];
        for ($p = $pm->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
            if ($p->localName === 'Folder') {
                $folder = trim($this->text($p, 'name') ?? '');
                if ($folder !== '') {
                    array_unshift($tags, mb_substr($folder, 0, 40));
                }
            }
        }
        if ($tags !== []) {
            $props['tags'] = array_values(array_unique($tags));
        }

        $style = $this->style($pm);
        if ($style !== []) {
            $props += $style;
        }

        $feature = ['type' => 'Feature', 'properties' => $props, 'geometry' => $this->geometry($i, $pm)];
        if ($pm->hasAttribute('id')) {
            $feature['id'] = $pm->getAttribute('id');
        }
        return $feature;
    }

    /** @return array<string, mixed>|null */
    private function geometry(int $i, DOMElement $pm): ?array
    {
        $polys = $this->all('.//*[local-name()="Polygon"]', $pm);
        if ($polys === []) {
            foreach (['Point', 'LineString', 'LinearRing', 'Model', 'Track', 'MultiTrack'] as $t) {
                if ($this->all('.//*[local-name()="' . $t . '"]', $pm) !== []) {
                    return ['type' => $t === 'LinearRing' ? 'LineString' : $t, 'coordinates' => []];
                }
            }
            return null;
        }
        $out = [];
        foreach ($polys as $poly) {
            $rings = [];
            foreach (['outerBoundaryIs', 'innerBoundaryIs'] as $b) {
                foreach ($this->all('./*[local-name()="' . $b . '"]/*[local-name()="LinearRing"]/*[local-name()="coordinates"]', $poly) as $c) {
                    $rings[] = $this->ring($i, $c->textContent);
                }
            }
            $out[] = $rings;
        }
        return count($out) === 1
            ? ['type' => 'Polygon', 'coordinates' => $out[0]]
            : ['type' => 'MultiPolygon', 'coordinates' => $out];
    }

    /** "boylam,enlem[,yükseklik] …" metnini noktalara çevirir; kapanmamış halkayı kapatır. */
    private function ring(int $i, string $text): array
    {
        $pts = [];
        foreach (preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $tuple) {
            $parts = explode(',', $tuple);
            if (count($parts) < 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
                // Bozuk nokta: geometri denetimi yakalasın diye metin olarak bırak.
                $pts[] = [$tuple, null];
                continue;
            }
            $pt = [(float) $parts[0], (float) $parts[1]];
            if (isset($parts[2]) && is_numeric($parts[2])) {
                $pt[] = (float) $parts[2];
            }
            $pts[] = $pt;
        }
        $n = count($pts);
        if ($n >= 3 && is_float($pts[0][0]) && is_float($pts[$n - 1][0])
            && ($pts[0][0] !== $pts[$n - 1][0] || $pts[0][1] !== $pts[$n - 1][1])) {
            $pts[] = $pts[0];
            $this->warnings[] = ['index' => $i, 'message' => 'kapanmamış halka kapatıldı'];
        }
        return $pts;
    }

    /**
     * Placemark'ın stilini simplestyle özelliklerine çevirir.
     *
     * @return array<string, mixed>
     */
    private function style(DOMElement $pm): array
    {
        $style = $this->children($pm, 'Style')[0] ?? null;
        if ($style === null) {
            $url = $this->text($pm, 'styleUrl');
            $id = $url !== null && str_starts_with(trim($url), '#') ? substr(trim($url), 1) : null;
            if ($id !== null && isset($this->styleMaps[$id])) {
                $id = ltrim($this->styleMaps[$id], '#');
            }
            $style = $id !== null ? ($this->styles[$id] ?? null) : null;
        }
        if ($style === null) {
            return [];
        }
        $out = [];
        $poly = $this->children($style, 'PolyStyle')[0] ?? null;
        $line = $this->children($style, 'LineStyle')[0] ?? null;
        if ($poly !== null) {
            $c = self::color($this->text($poly, 'color'));
            if ($c !== null) {
                $out['fill'] = $c[0];
                $out['fill-opacity'] = $c[1];
            }
            if (trim($this->text($poly, 'fill') ?? '1') === '0') {
                $out['fill-opacity'] = 0;
            }
        }
        if ($line !== null) {
            $c = self::color($this->text($line, 'color'));
            if ($c !== null) {
                $out['stroke'] = $c[0];
                $out['stroke-opacity'] = $c[1];
            }
            $w = $this->text($line, 'width');
            if ($w !== null && is_numeric(trim($w))) {
                $out['stroke-width'] = (float) trim($w);
            }
        }
        return $out;
    }

    /**
     * KML rengi (aabbggrr) → ['#rrggbb', saydamlık].
     *
     * @return array{0: string, 1: float}|null
     */
    public static function color(?string $kml): ?array
    {
        $kml = strtolower(trim((string) $kml));
        if (!preg_match('/^#?([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/', $kml, $m)) {
            return null;
        }
        return ['#' . $m[4] . $m[3] . $m[2], round(hexdec($m[1]) / 255, 3)];
    }

    /** @return list<DOMElement> */
    private function all(string $query, ?DOMElement $ctx = null): array
    {
        $out = [];
        foreach ($this->xp->query($query, $ctx) ?: [] as $n) {
            if ($n instanceof DOMElement) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** @return list<DOMElement> */
    private function children(DOMElement $el, string $name): array
    {
        $out = [];
        foreach ($el->childNodes as $n) {
            if ($n instanceof DOMElement && $n->localName === $name) {
                $out[] = $n;
            }
        }
        return $out;
    }

    private function text(DOMElement $el, string $name): ?string
    {
        $c = $this->children($el, $name)[0] ?? null;
        return $c?->textContent;
    }
}
