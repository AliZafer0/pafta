<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Zones\GeoJsonImport;
use Pafta\Zones\KmlImport;
use PHPUnit\Framework\TestCase;

final class KmlImportTest extends TestCase
{
    private const RING = '30.7,36.9,0 30.71,36.9,0 30.71,36.91,0 30.7,36.9,0';

    private static function kml(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><kml xmlns="http://www.opengis.net/kml/2.2"><Document>' . $body . '</Document></kml>';
    }

    private static function poly(string $ring = self::RING, string $inner = ''): string
    {
        return '<Polygon><outerBoundaryIs><LinearRing><coordinates>' . $ring . '</coordinates></LinearRing></outerBoundaryIs>'
            . ($inner !== '' ? '<innerBoundaryIs><LinearRing><coordinates>' . $inner . '</coordinates></LinearRing></innerBoundaryIs>' : '')
            . '</Polygon>';
    }

    public function testConvertsPlacemarkWithStyleFolderAndExtendedData(): void
    {
        $k = KmlImport::convert(self::kml(
            '<Style id="s"><LineStyle><color>ff0000ff</color><width>3</width></LineStyle><PolyStyle><color>7f00ff00</color></PolyStyle></Style>'
            . '<StyleMap id="m"><Pair><key>normal</key><styleUrl>#s</styleUrl></Pair><Pair><key>highlight</key><styleUrl>#yok</styleUrl></Pair></StyleMap>'
            . '<Folder><name>Tarlalar</name><Placemark id="p-1"><name>Kuzey tarla</name><description>buğday</description><styleUrl>#m</styleUrl>'
            . '<ExtendedData><Data name="ada"><value>12</value></Data><SchemaData><SimpleData name="parsel">7</SimpleData></SchemaData></ExtendedData>'
            . self::poly() . '</Placemark></Folder>'
        ));
        self::assertNull($k->fatal);
        $f = $k->geojson['features'][0];
        self::assertSame('p-1', $f['id']);
        self::assertSame('Polygon', $f['geometry']['type']);
        self::assertSame([30.7, 36.9, 0.0], $f['geometry']['coordinates'][0][0]);
        self::assertSame('Kuzey tarla', $f['properties']['name']);
        self::assertSame(['Tarlalar'], $f['properties']['tags']);
        self::assertSame('12', $f['properties']['ada']);
        self::assertSame('7', $f['properties']['parsel']);
        self::assertSame('#ff0000', $f['properties']['stroke']);
        self::assertSame('#00ff00', $f['properties']['fill']);
        self::assertSame(0.498, $f['properties']['fill-opacity']);

        $plan = GeoJsonImport::plan($k->geojson, $k->warnings);
        self::assertCount(1, $plan->valid);
        $v = $plan->valid[0]['values'];
        self::assertSame('Kuzey tarla', $v['name']);
        self::assertSame('["Tarlalar"]', $v['tags_json']);
        self::assertStringContainsString('"weight":3', $v['style_json']);
        self::assertStringContainsString('"kaynak_id":"p-1"', $v['meta_json']);
    }

    public function testMultiGeometryBecomesMultiPolygonAndOthersAreRejected(): void
    {
        $k = KmlImport::convert(self::kml(
            '<Placemark><name>İki parça</name><MultiGeometry>' . self::poly()
            . self::poly('31.7,36.9 31.71,36.9 31.71,36.91 31.7,36.9') . '</MultiGeometry></Placemark>'
            . '<Placemark><name>Nokta</name><Point><coordinates>30,36</coordinates></Point></Placemark>'
            . '<Placemark><name>Boş</name></Placemark>'
        ));
        $plan = GeoJsonImport::plan($k->geojson, $k->warnings);
        self::assertSame(3, $plan->total);
        self::assertCount(1, $plan->valid);
        self::assertSame('MultiPolygon', $k->geojson['features'][0]['geometry']['type']);
        self::assertSame(2, $plan->invalidCount);
        self::assertStringContainsString('Point desteklenmiyor', $plan->invalid[0]['errors'][0]);
        self::assertSame('geometrisi yok', $plan->invalid[1]['errors'][0]);
    }

    public function testClosesOpenRingWithWarningAndKeepsHoles(): void
    {
        $k = KmlImport::convert(self::kml('<Placemark>' . self::poly(
            '30.7,36.9 30.8,36.9 30.8,37.0 30.7,37.0',
            '30.72,36.92 30.74,36.92 30.74,36.94 30.72,36.92'
        ) . '</Placemark>'));
        $coords = $k->geojson['features'][0]['geometry']['coordinates'];
        self::assertCount(2, $coords);
        self::assertCount(5, $coords[0]);
        self::assertSame($coords[0][0], $coords[0][4]);
        $plan = GeoJsonImport::plan($k->geojson, $k->warnings);
        self::assertCount(1, $plan->valid);
        self::assertSame('kapanmamış halka kapatıldı', $plan->warnings[0]['message']);
    }

    public function testFillZeroMakesFillTransparent(): void
    {
        $k = KmlImport::convert(self::kml('<Placemark><Style><PolyStyle><color>ff112233</color><fill>0</fill></PolyStyle></Style>' . self::poly() . '</Placemark>'));
        $p = $k->geojson['features'][0]['properties'];
        self::assertSame('#332211', $p['fill']);
        self::assertSame(0, $p['fill-opacity']);
    }

    public function testRejectsEntitiesAndDoctype(): void
    {
        $xxe = '<?xml version="1.0"?><!DOCTYPE kml [<!ENTITY x SYSTEM "file:///etc/passwd">]><kml><Document><Placemark><name>&x;</name></Placemark></Document></kml>';
        self::assertNotNull(KmlImport::convert($xxe)->fatal);
        $bomb = '<?xml version="1.0"?><!doctype kml><kml/>';
        self::assertNotNull(KmlImport::convert($bomb)->fatal);
    }

    public function testRejectsNonKmlAndBrokenXml(): void
    {
        self::assertStringContainsString('<kml>', (string) KmlImport::convert('<gpx/>')->fatal);
        self::assertStringContainsString('XML', (string) KmlImport::convert('<kml><Placemark>')->fatal);
        self::assertStringContainsString('KMZ', (string) KmlImport::convert("PK\x03\x04abc")->fatal);
    }

    public function testBadCoordinatesAreRejectedNotFatal(): void
    {
        $k = KmlImport::convert(self::kml('<Placemark>' . self::poly('a,b 30.71,36.9 30.71,36.91 a,b') . '</Placemark>'));
        self::assertNull($k->fatal);
        $plan = GeoJsonImport::plan($k->geojson, $k->warnings);
        self::assertSame(1, $plan->invalidCount);
    }

    public function testColor(): void
    {
        self::assertSame(['#aabbcc', 1.0], KmlImport::color('ffccbbaa'));
        self::assertNull(KmlImport::color('red'));
    }
}
