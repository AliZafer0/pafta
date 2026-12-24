<?php

declare(strict_types=1);

namespace Pafta\Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * İçe aktarma ucunun veritabanıyla uçtan uca testi. Gerçek bir PHP sunucusu başlatır ve HTTP ile konuşur.
 *
 * Yalnız PAFTA_TEST_DSN (ve gerekirse PAFTA_TEST_USER / PAFTA_TEST_PASS) verilince çalışır.
 * Veritabanı boş ve şeması yüklenmiş olmalı; test zones tablosunu boşaltır. CI bunu MariaDB servisiyle yapar.
 */
final class ImportApiTest extends TestCase
{
    private const MAX_ZONES = 5;

    /** @var resource|null */
    private static $server = null;
    private static string $base = '';
    private static string $cache = '';

    public static function setUpBeforeClass(): void
    {
        if (!getenv('PAFTA_TEST_DSN')) {
            return;
        }
        $port = random_int(20_000, 40_000);
        self::$base = "http://127.0.0.1:$port";
        self::$cache = sys_get_temp_dir() . '/pafta-it-' . bin2hex(random_bytes(4));
        $env = [
            'DB_DSN' => getenv('PAFTA_TEST_DSN'),
            'DB_USER' => (string) getenv('PAFTA_TEST_USER'),
            'DB_PASS' => (string) getenv('PAFTA_TEST_PASS'),
            'MAX_ZONES' => (string) self::MAX_ZONES,
            'CACHE_DIR' => self::$cache,
            'PATH' => (string) getenv('PATH'),
        ];
        $root = dirname(__DIR__, 2);
        self::$server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/public/index.php"],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            $env,
        );
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', $port)) {
                return;
            }
            usleep(100_000);
        }
        self::fail('PHP sunucusu başlamadı');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            exec('rm -rf ' . escapeshellarg(self::$cache));
        }
    }

    protected function setUp(): void
    {
        if (!getenv('PAFTA_TEST_DSN')) {
            self::markTestSkipped('PAFTA_TEST_DSN verilmedi');
        }
        self::pdo()->exec('DELETE FROM zones');
        exec('rm -rf ' . escapeshellarg(self::$cache . '/rl'));
    }

    private static function pdo(): PDO
    {
        return new PDO((string) getenv('PAFTA_TEST_DSN'), (string) getenv('PAFTA_TEST_USER'), (string) getenv('PAFTA_TEST_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private static function rows(): int
    {
        return (int) self::pdo()->query('SELECT COUNT(*) FROM zones')->fetchColumn();
    }

    /**
     * @param array<string, string> $headers
     * @return array{0: int, 1: array<string, mixed>|null}
     */
    private static function post(string $path, string $body, array $headers = ['Content-Type' => 'application/geo+json'], string $method = 'POST'): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = "$k: $v";
        }
        $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $lines), 'content' => $body, 'ignore_errors' => true, 'timeout' => 20]]);
        $raw = file_get_contents(self::$base . $path, false, $ctx);
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        return [(int) ($m[1] ?? 0), json_decode((string) $raw, true)];
    }

    /** @return array{0: int, 1: array<string, string>, 2: string} */
    private static function get(string $path): array
    {
        $raw = file_get_contents(self::$base . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]));
        preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m);
        $headers = [];
        foreach (array_slice($http_response_header, 1) as $h) {
            [$k, $v] = array_map('trim', explode(':', $h, 2)) + [1 => ''];
            $headers[strtolower($k)] = $v;
        }
        return [(int) ($m[1] ?? 0), $headers, (string) $raw];
    }

    private static function square(float $x, float $y, string $name = 'K'): array
    {
        $d = 0.01;
        return ['type' => 'Feature', 'properties' => ['name' => $name], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[$x, $y], [$x + $d, $y], [$x + $d, $y + $d], [$x, $y + $d], [$x, $y]]]]];
    }

    private static function fc(array ...$features): string
    {
        return json_encode(['type' => 'FeatureCollection', 'features' => $features], JSON_THROW_ON_ERROR);
    }

    private const BOWTIE = ['type' => 'Feature', 'properties' => ['name' => 'papyon'], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]];

    public function testImportsAndComputesDerivedFields(): void
    {
        [$status, $json] = self::post('/api/v1/zones/import', self::fc(self::square(30, 37, 'Bir'), self::square(31, 37, 'İki')));
        self::assertSame(201, $status, json_encode($json));
        self::assertSame(2, $json['imported']);
        self::assertSame(['Bir', 'İki'], array_column($json['zones'], 'name'));

        $row = self::pdo()->query("SELECT area_m2, centroid_json FROM zones WHERE name = 'Bir'")->fetch(PDO::FETCH_ASSOC);
        self::assertEqualsWithDelta(985_000, (float) $row['area_m2'], 15_000);
        self::assertNotNull($row['centroid_json'], 'tetikleyici merkezi hesaplamalı');
    }

    public function testRejectsAllWhenOneIsInvalidUnlessSkip(): void
    {
        [$status, $json] = self::post('/api/v1/zones/import', self::fc(self::square(30, 37), self::BOWTIE));
        self::assertSame(422, $status);
        self::assertSame('import_invalid', $json['error']);
        self::assertSame(1, $json['report']['invalid']);
        self::assertSame(0, self::rows(), 'hiçbir şey yazılmamalı');

        [$status, $json] = self::post('/api/v1/zones/import?on_error=skip', self::fc(self::square(30, 37), self::BOWTIE));
        self::assertSame(201, $status);
        self::assertSame(1, $json['imported']);
        self::assertSame(1, self::rows());
    }

    public function testDryRunWritesNothing(): void
    {
        [$status, $json] = self::post('/api/v1/zones/import?dry_run=1', self::fc(self::square(30, 37), self::BOWTIE));
        self::assertSame(200, $status);
        self::assertTrue($json['dry_run']);
        self::assertSame(0, $json['would_import']);
        self::assertSame(0, self::rows());
    }

    public function testImportsKml(): void
    {
        $kml = '<?xml version="1.0"?><kml xmlns="http://www.opengis.net/kml/2.2"><Document><Placemark><name>Kml</name>'
            . '<Polygon><outerBoundaryIs><LinearRing><coordinates>30,37 30.01,37 30.01,37.01 30,37.01</coordinates></LinearRing></outerBoundaryIs></Polygon>'
            . '</Placemark></Document></kml>';
        $type = ['Content-Type' => 'application/vnd.google-earth.kml+xml'];
        [$status, $json] = self::post('/api/v1/zones/import?dry_run=1', $kml, $type);
        self::assertSame(200, $status, json_encode($json));
        self::assertSame('FeatureCollection', $json['geojson']['type']);
        self::assertSame(1, $json['report']['warning_count'], 'kapanmamış halka uyarısı');
        self::assertSame(0, self::rows());

        [$status, $json] = self::post('/api/v1/zones/import', $kml, $type);
        self::assertSame(201, $status, json_encode($json));
        self::assertSame(['Kml'], array_column($json['zones'], 'name'));

        [$status, $json] = self::post('/api/v1/zones/import', '<?xml version="1.0"?><!DOCTYPE kml [<!ENTITY x "y">]><kml/>', $type);
        self::assertSame(422, $status);
        self::assertSame('invalid_kml', $json['error']);
    }

    public function testExportsSelectionAsGeoJsonAndKml(): void
    {
        [, $json] = self::post('/api/v1/zones/import', self::fc(self::square(30, 37, 'Kuzey Tarla'), self::square(31, 37, 'Güney'), self::square(40, 39, 'Uzak')));
        $ids = array_column($json['zones'], 'id');

        [$status, $h, $body] = self::get('/api/v1/zones/export');
        self::assertSame(200, $status, $body);
        self::assertSame('3', $h['x-pafta-count']);
        self::assertStringStartsWith('application/geo+json', $h['content-type']);
        self::assertMatchesRegularExpression('/attachment; filename="pafta-\d{4}-\d{2}-\d{2}\.geojson"/', $h['content-disposition']);
        self::assertCount(3, json_decode($body, true)['features']);

        [$status, $h, $body] = self::get('/api/v1/zones/export?format=kml&ids=' . $ids[0]);
        self::assertSame(200, $status, $body);
        self::assertSame('attachment; filename="kuzey-tarla.kml"', $h['content-disposition']);
        self::assertStringContainsString('<name>Kuzey Tarla</name>', $body);

        // Haritada görünen alan: yalnız 30–32 boylamları
        [$status, $h] = self::get('/api/v1/zones/export?bbox=29.5,36.5,32,37.5');
        self::assertSame('2', $h['x-pafta-count']);
        [$status, $h] = self::get('/api/v1/zones/export?q=uza&bbox=29.5,36.5,41,40');
        self::assertSame('1', $h['x-pafta-count']);

        // Dışa aktarılan KML geri alınabilir
        [, , $kml] = self::get('/api/v1/zones/export?format=kml');
        [$status, $json] = self::post('/api/v1/zones/import?dry_run=1', $kml, ['Content-Type' => 'application/vnd.google-earth.kml+xml']);
        self::assertSame(200, $status);
        self::assertSame(3, $json['would_import']);

        [$status] = self::get('/api/v1/zones/export?bbox=10,10,5,5');
        self::assertSame(400, $status);
        [$status] = self::get('/api/v1/zones/export?ids=abc');
        self::assertSame(400, $status);
        [$status] = self::get('/api/v1/zones/export?format=shp');
        self::assertSame(400, $status);
        [$status] = self::get('/api/v1/zones/export?ids=999999');
        self::assertSame(404, $status);
    }

    public function testExportsAreaReportAsCsv(): void
    {
        [, $json] = self::post('/api/v1/zones/import', self::fc(self::square(30, 37, 'Kuzey Tarla'), self::square(31, 37, '=1+1')));
        $ids = array_column($json['zones'], 'id');

        [$status, $h, $body] = self::get('/api/v1/zones/export?format=csv');
        self::assertSame(200, $status, $body);
        self::assertStringStartsWith('text/csv; charset=utf-8', $h['content-type']);
        self::assertMatchesRegularExpression('/filename="pafta-\d{4}-\d{2}-\d{2}-alan-raporu\.csv"/', $h['content-disposition']);
        self::assertSame('2', $h['x-pafta-count']);
        $lines = explode("\r\n", trim($body));
        self::assertCount(3, $lines);
        $first = str_getcsv($lines[1], ',', '"', '');
        self::assertSame((string) $ids[0], $first[0]);
        self::assertSame('Kuzey Tarla', $first[1]);
        // 0,01° kare, 37° enlemde ≈ 1,11 km × 0,89 km
        self::assertEqualsWithDelta(986_000, (float) $first[3], 15_000);
        self::assertEqualsWithDelta((float) $first[3], (float) $h['x-pafta-total-area-m2'] / 2, 2_000);
        self::assertNotSame('', $first[10], 'merkez veritabanından gelir');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $first[12]);
        self::assertSame("'=1+1", str_getcsv($lines[2], ',', '"', '')[1], 'formül etkisizleşir');

        [$status, $h, $body] = self::get('/api/v1/zones/export?format=csv&excel=1&ids=' . $ids[0]);
        self::assertSame(200, $status);
        self::assertSame('attachment; filename="kuzey-tarla-alan-raporu.csv"', $h['content-disposition']);
        self::assertStringStartsWith("\u{FEFF}kimlik;ad;", $body);
    }

    public function testLoadsZonesInViewport(): void
    {
        [$status] = self::post('/api/v1/zones/import', self::fc(self::square(30, 37, 'Bir'), self::square(31, 37, 'İki'), self::square(179.985, 0, 'Meridyen')));
        self::assertSame(201, $status);
        $get = static function (string $q): array {
            [$st, , $raw] = self::get("/api/v1/zones?$q");
            return [$st, json_decode($raw, true)];
        };

        [$st, $json] = $get('bbox=29.9,36.9,30.5,37.5');
        self::assertSame(200, $st);
        self::assertSame(['Bir'], array_column($json['items'], 'name'));
        self::assertFalse($json['truncated']);
        self::assertSame('Polygon', $json['items'][0]['geometry']['type'], 'geometri de gelmeli');

        // 180. meridyeni aşan görünüm: batı > doğu
        [, $json] = $get('bbox=170,-1,-170,1');
        self::assertSame(['Meridyen'], array_column($json['items'], 'name'));
        self::assertCount(2, $json['bbox']);

        // sınır: büyükten küçüğe, kalanı için truncated
        [, $json] = $get('bbox=-180,-90,180,90&limit=2');
        self::assertCount(2, $json['items']);
        self::assertTrue($json['truncated']);

        [, $json] = $get('extent=1');
        self::assertSame(3, $json['count']);
        self::assertEqualsWithDelta([30, 0, 179.995, 37.01], $json['bbox'], 1e-6);

        foreach (['1,2,3', '30,37,31,36', 'a,b,c,d', '1e1,0,20,10', '-190,0,10,10', '0,0,0,10'] as $bad) {
            [$st, $json] = $get('bbox=' . rawurlencode($bad));
            self::assertSame(400, $st, $bad);
            self::assertSame('invalid_bbox', $json['error']);
        }
    }

    /** @param list<list<array{float, float}>> $rings */
    private static function polygon(string $name, array ...$rings): array
    {
        return ['type' => 'Feature', 'properties' => ['name' => $name], 'geometry' => ['type' => 'Polygon', 'coordinates' => $rings]];
    }

    /** @return list<array{float, float}> */
    private static function ring(float $w, float $s, float $e, float $n): array
    {
        return [[$w, $s], [$e, $s], [$e, $n], [$w, $n], [$w, $s]];
    }

    public function testFindsZonesContainingPoint(): void
    {
        $multi = ['type' => 'Feature', 'properties' => ['name' => 'Çok parça'], 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [
            [self::ring(32, 37, 32.1, 37.1)],
            [self::ring(33, 37, 33.1, 37.1)],
        ]]];
        [$status, $json] = self::post('/api/v1/zones/import', self::fc(
            self::polygon('Büyük', self::ring(30, 37, 31, 38)),
            self::polygon('Delikli', self::ring(30.2, 37.2, 30.8, 37.8), array_reverse(self::ring(30.4, 37.4, 30.6, 37.6))),
            self::polygon('Küçük', self::ring(30.45, 37.45, 30.55, 37.55)),
            $multi,
        ));
        self::assertSame(201, $status, json_encode($json));
        $at = static function (string $q): array {
            [$st, , $raw] = self::get("/api/v1/zones?point=$q");
            return [$st, json_decode($raw, true)];
        };
        $names = static fn (array $json): array => array_column($json['items'], 'name');

        [$st, $json] = $at('30.5,37.5');
        self::assertSame(200, $st);
        self::assertSame(['Küçük', 'Büyük'], $names($json), 'delikteki nokta delikli bölgede sayılmaz; en içteki önce');
        self::assertSame([30.5, 37.5], $json['point']);
        self::assertArrayNotHasKey('geometry', $json['items'][0], 'öntanımlı olarak geometri gelmez');
        self::assertSame('Polygon', $json['items'][0]['bbox']['type'], 'haritayı yerleştirmek için sınır kutusu');
        self::assertIsInt($json['revision']);

        self::assertSame(['Delikli', 'Büyük'], $names($at('30.3,37.3')[1]));
        self::assertSame(['Büyük'], $names($at('30.9,37.9')[1]));
        self::assertSame(['Çok parça'], $names($at('33.05,37.05')[1]), 'çok parçalı bölgenin ikinci parçası');
        self::assertSame([], $names($at('32.5,37.05')[1]), 'parçaların arası: kutu içerir, geometri içermez');
        self::assertFalse($json['items'][0]['edge'] ?? true);
        [, $edge] = $at('30,37.5');
        self::assertSame(['Büyük'], $names($edge), 'sınırın üstü içeride sayılır');
        self::assertTrue($edge['items'][0]['edge'], 've işaretlenir');
        self::assertSame([true, false], array_column($at('30.4,37.5')[1]['items'], 'edge'), 'deliğin kenarı da sınırdır');
        self::assertSame([], $names($at('-30.5,37.5')[1]));

        [, $json] = $at('30.5,37.5&limit=1&with=geometry');
        self::assertSame(['Küçük'], $names($json));
        self::assertTrue($json['truncated']);
        self::assertSame('Polygon', $json['items'][0]['geometry']['type']);

        foreach (['30.5', '1e1,2', '200,0', '0,91', 'a,b', ''] as $bad) {
            [$st, $json] = $at(rawurlencode($bad));
            self::assertSame(400, $st, $bad);
            self::assertSame('invalid_point', $json['error']);
        }
    }

    public function testOverlapGateBeforeSaving(): void
    {
        $json = ['Content-Type' => 'application/json'];
        $poly = static fn (float ...$r): array => ['type' => 'Polygon', 'coordinates' => [self::ring(...$r)]];
        [$st, $a] = self::post('/api/v1/zones', json_encode(['name' => 'Tarla', 'geometry' => $poly(30, 37, 31, 38)]), $json);
        self::assertSame(201, $st);
        [$st, $b] = self::post('/api/v1/zones', json_encode(['name' => 'Bağ', 'geometry' => $poly(32, 37, 33, 38)]), $json);
        self::assertSame(201, $st);

        // Varsayılan "allow": eski istemci örtüşen bölgeyi yine kaydeder.
        [$st] = self::post('/api/v1/zones', json_encode(['name' => 'Eski istemci', 'geometry' => $poly(30.9, 37, 31.1, 38)]), $json);
        self::assertSame(201, $st);
        self::pdo()->exec("DELETE FROM zones WHERE name = 'Eski istemci'");

        // Yeni bölge Tarla'yla örtüşüyor: kaydedilmez, kim olduğu ve ortak alan döner.
        $over = $poly(30.5, 37.5, 31.5, 38.5);
        [$st, $r] = self::post('/api/v1/zones', json_encode(['name' => 'Yeni', 'geometry' => $over, 'on_overlap' => 'reject']), $json);
        self::assertSame(409, $st, json_encode($r));
        self::assertSame('overlap', $r['error']);
        self::assertSame([$a['id']], $r['blocking']);
        self::assertSame('Bu bölge "Tarla" ile örtüşüyor.', $r['message']);
        self::assertSame('Polygon', $r['intersections']['items'][0]['overlap']['type']);
        self::assertEqualsWithDelta(0.25, $r['intersections']['items'][0]['share_of_zone'], 0.01, 'alansız kaydedilmiş bölgenin payı geometriden');
        self::assertSame(2, self::rows());

        // Kullanıcı onayladı: izin verilen bölgeyle örtüşmeye izin var.
        [$st, $c] = self::post('/api/v1/zones', json_encode(['name' => 'Yeni', 'geometry' => $over, 'on_overlap' => 'reject', 'allow_overlap_with' => [$a['id']]]), $json);
        self::assertSame(201, $st);

        // Yalnız kenarı değen bölge engel değildir; kendisiyle çakışmaz.
        [$st] = self::post("/api/v1/zones/{$b['id']}", json_encode(['geometry' => $poly(31.5, 37, 33, 38), 'on_overlap' => 'reject', 'allow_overlap_with' => []]), $json, 'PUT');
        self::assertSame(200, $st, 'yalnız kenar değiyor');
        // Düzenlenen Bağ artık Yeni'yle örtüşüyor; izin verilen (Tarla) onu kurtarmaz.
        [$st, $r] = self::post("/api/v1/zones/{$b['id']}", json_encode(['geometry' => $poly(31.4, 37, 33, 38), 'on_overlap' => 'reject', 'allow_overlap_with' => [$a['id']]]), $json, 'PUT');
        self::assertSame(409, $st);
        self::assertSame([$c['id']], $r['blocking']);
        // Geometri gönderilmezse (yalnız ad) denetim yok.
        [$st] = self::post("/api/v1/zones/{$b['id']}", json_encode(['name' => 'Bağ evi', 'on_overlap' => 'reject']), $json, 'PUT');
        self::assertSame(200, $st);

        foreach ([['on_overlap' => 'sor'], ['allow_overlap_with' => 'hepsi'], ['allow_overlap_with' => [0]], ['allow_overlap_with' => ['1']]] as $bad) {
            [$st, $r] = self::post('/api/v1/zones', json_encode(['geometry' => $poly(10, 10, 11, 11)] + $bad), $json);
            self::assertSame(422, $st, json_encode($bad));
        }
    }

    public function testCircleRoundTrip(): void
    {
        $json = ['Content-Type' => 'application/json'];
        $shape = ['type' => 'circle', 'center' => [29.0, 41.0], 'radius_m' => 1200.0];
        $g = \Pafta\Tests\ZoneInputTest::circle(29, 41, 1200);
        [$st, $z] = self::post('/api/v1/zones', json_encode(['name' => 'Kuyu', 'geometry' => $g, 'meta' => ['shape' => $shape]]), $json);
        self::assertSame(201, $st, json_encode($z));
        [, , $raw] = self::get("/api/v1/zones/{$z['id']}");
        $row = json_decode($raw, true);
        self::assertEquals($shape, $row['meta']['shape']);
        self::assertEqualsWithDelta(M_PI * 1200 ** 2, \Pafta\Geo\Area::of($g), M_PI * 1200 ** 2 * 0.003, '96 köşeli çokgen dairenin alanına çok yakın');

        // Yarıçap değişip geometri değişmezse kabul edilmez.
        [$st, $r] = self::post("/api/v1/zones/{$z['id']}", json_encode(['geometry' => $g, 'meta' => ['shape' => ['radius_m' => 2000] + $shape]]), $json, 'PUT');
        self::assertSame(422, $st);
        self::assertStringContainsString('meta.shape', json_encode($r, JSON_UNESCAPED_UNICODE));

        // GeoJSON'a "shape" özelliğiyle gider, geri alınınca daire olarak gelir.
        [, , $out] = self::get("/api/v1/zones/export?format=geojson&ids={$z['id']}");
        $fc = json_decode($out, true);
        self::assertEquals($shape, $fc['features'][0]['properties']['shape']);
        [$st, $imp] = self::post('/api/v1/zones/import', json_encode($fc));
        self::assertSame(201, $st, json_encode($imp));
        $id = max(array_column(self::pdo()->query('SELECT id FROM zones')->fetchAll(), 'id'));
        self::assertEquals($shape, json_decode((string) self::pdo()->query("SELECT meta_json FROM zones WHERE id = $id")->fetchColumn(), true)['shape']);
    }

    public function testFindsIntersectingZones(): void
    {
        [$status, $json] = self::post('/api/v1/zones/import', self::fc(
            self::polygon('A', self::ring(30, 37, 31, 38)),
            self::polygon('B örten', self::ring(30.5, 37.5, 31.5, 38.5)),
            self::polygon('C kenar', self::ring(31, 37, 32, 38)),
            self::polygon('D köşe', self::ring(31, 38, 32, 39)),
            self::polygon('F içte', self::ring(30.2, 37.2, 30.3, 37.3)),
        ));
        self::assertSame(201, $status, json_encode($json));
        $ids = array_column($json['zones'], 'id', 'name');

        [$st, , $raw] = self::get("/api/v1/zones/{$ids['A']}/intersections");
        self::assertSame(200, $st);
        $r = json_decode($raw, true);
        self::assertSame(['B örten', 'F içte', 'C kenar', 'D köşe'], array_column($r['items'], 'name'), 'ortak alanı büyükten küçüğe; değenler sonda');
        self::assertSame(['overlap', 'overlap', 'touch', 'touch'], array_column($r['items'], 'kind'));
        self::assertSame(2, $r['overlapping']);
        [$b, $f, $c] = $r['items'];
        self::assertEqualsWithDelta(0.25, $b['share_of_query'], 0.01, 'B, A\'nın yaklaşık dörtte birini örter');
        self::assertEqualsWithDelta(0.25, $b['share_of_zone'], 0.01);
        self::assertSame('Polygon', $b['overlap']['type']);
        self::assertNull($b['relation']);
        self::assertSame(['covers', 1.0], [$f['relation'], (float) $f['share_of_zone']], 'F tamamen A\'nın içinde');
        self::assertSame([0.0, null], [(float) $c['overlap_m2'], $c['overlap']], 'ortak kenarın alanı yok');
        self::assertFalse($r['truncated']);
        self::assertGreaterThan(0, $r['area_m2']);

        // kaydedilmemiş geometri: F'nin içinde küçük bir kare
        $tiny = ['type' => 'Polygon', 'coordinates' => [self::ring(30.25, 37.25, 30.26, 37.26)]];
        [$st, $json] = self::post('/api/v1/zones/intersections', json_encode(['geometry' => $tiny]), ['Content-Type' => 'application/json']);
        self::assertSame(200, $st);
        self::assertSame(['A', 'F içte'], array_column($json['items'], 'name'));
        self::assertSame(['inside', 'inside'], array_column($json['items'], 'relation'));
        self::assertEqualsWithDelta(1.0, $json['items'][0]['share_of_query'], 1e-3);

        [, $json] = self::post('/api/v1/zones/intersections', json_encode(['geometry' => $tiny, 'exclude' => $ids['A']]), ['Content-Type' => 'application/json']);
        self::assertSame(['F içte'], array_column($json['items'], 'name'), 'düzenlenen bölge kendisiyle çakışmaz');

        [, $json] = self::post('/api/v1/zones/intersections', json_encode(['geometry' => ['type' => 'Polygon', 'coordinates' => [self::ring(10, 10, 11, 11)]]]), ['Content-Type' => 'application/json']);
        self::assertSame([0, []], [$json['count'], $json['items']]);

        foreach ([
            ['geometry' => self::BOWTIE['geometry']],
            ['geometry' => ['type' => 'Point', 'coordinates' => [1, 2]]],
            ['geometry' => $tiny, 'exclude' => 'A'],
            ['geometri' => $tiny],
        ] as $bad) {
            [$st, $json] = self::post('/api/v1/zones/intersections', json_encode($bad), ['Content-Type' => 'application/json']);
            self::assertSame(422, $st, json_encode($bad));
            self::assertSame('validation_failed', $json['error']);
        }
        self::assertSame(400, self::post('/api/v1/zones/intersections', '[]', ['Content-Type' => 'application/json'])[0], 'nesne olmayan gövde');
        self::assertSame(404, self::get('/api/v1/zones/999999/intersections')[0]);
        self::assertSame(404, self::get('/api/v1/zones/abc/intersections')[0]);
    }

    public function testRevisionTracksEveryWrite(): void
    {
        $rev = static fn (): int => json_decode(self::get('/api/v1/zones?revision=1')[2], true)['revision'];
        $r0 = $rev();
        [$status] = self::post('/api/v1/zones/import', self::fc(self::square(30, 37, 'Bir'), self::square(31, 37, 'İki')));
        self::assertSame(201, $status);
        self::assertSame($r0 + 2, $rev(), 'her eklenen bölge sürümü bir artırır');

        [, , $raw] = self::get('/api/v1/zones?bbox=29,36,32,38');
        self::assertSame($r0 + 2, json_decode($raw, true)['revision'], 'görünen alan yanıtı sürümü taşır');

        $pdo = self::pdo();
        $pdo->exec("UPDATE zones SET name = 'Bir (yeni)' WHERE name = 'Bir'");
        self::assertSame($r0 + 3, $rev(), 'güncelleme');
        $pdo->exec("DELETE FROM zones WHERE name = 'İki'");
        self::assertSame($r0 + 4, $rev(), 'silme');
        $pdo->exec("UPDATE zones SET name = 'yok' WHERE name = 'bulunmayan'");
        self::assertSame($r0 + 4, $rev(), 'hiçbir satıra dokunmayan yazma sürümü değiştirmez');
    }

    public function testExtentOfEmptyTableIsNull(): void
    {
        [, , $raw] = self::get('/api/v1/zones?extent=1');
        self::assertSame(['count' => 0, 'bbox' => null], json_decode($raw, true));
    }

    public function testZoneLimitIsAllOrNothing(): void
    {
        $features = [];
        for ($i = 0; $i < self::MAX_ZONES + 1; $i++) {
            $features[] = self::square(30 + $i, 37);
        }
        [$status, $json] = self::post('/api/v1/zones/import', self::fc(...$features));
        self::assertSame(507, $status);
        self::assertSame(self::MAX_ZONES, $json['remaining']);
        self::assertSame(0, self::rows());
    }

    public function testSecurityChecks(): void
    {
        $body = self::fc(self::square(30, 37));

        [$status] = self::post('/api/v1/zones/import', $body, ['Content-Type' => 'text/plain']);
        self::assertSame(415, $status, 'basit form türleri reddedilir');

        [$status, $json] = self::post('/api/v1/zones/import', $body, ['Content-Type' => 'application/geo+json', 'Origin' => 'https://evil.example']);
        self::assertSame(403, $status);
        self::assertSame('cross_origin', $json['error']);

        [$status] = self::post('/api/v1/zones/import', $body, ['Content-Type' => 'application/geo+json', 'Sec-Fetch-Site' => 'cross-site']);
        self::assertSame(403, $status);

        [$status] = self::post('/api/v1/zones', json_encode(['geometry' => self::square(30, 37)['geometry']]), ['Content-Type' => 'application/json', 'Origin' => 'https://evil.example']);
        self::assertSame(403, $status, 'öteki yazma uçları da korunur');

        [$status] = self::post('/api/v1/zones/import', str_repeat(' ', 2_000_001) . $body);
        self::assertSame(413, $status, 'büyük gövde okunmadan reddedilir');

        $deep = str_repeat('[', 40) . str_repeat(']', 40);
        [$status] = self::post('/api/v1/zones/import', '{"type":"FeatureCollection","features":' . $deep . '}');
        self::assertSame(400, $status, 'aşırı iç içe JSON reddedilir');

        [$status] = self::post('/api/v1/zones/import?on_error[]=skip', $body);
        self::assertSame(400, $status);

        self::assertSame(0, self::rows());
    }

    public function testRequestRateLimit(): void
    {
        $body = self::fc(self::BOWTIE);
        $codes = [];
        for ($i = 0; $i < 11; $i++) {
            [$codes[]] = self::post('/api/v1/zones/import?dry_run=1', $body);
        }
        self::assertSame(422, $codes[0]);
        self::assertSame(429, $codes[10]);
    }
}
