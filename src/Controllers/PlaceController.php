<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Config;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use RuntimeException;

/**
 * Adres / yer araması (`GET /api/v1/places?q=...&provider=osm|google`).
 *
 * Varsayılan sağlayıcı OpenStreetMap Nominatim'dir. Nominatim'in kullanım kuralına uyulur
 * (https://operations.osmfoundation.org/policies/nominatim/):
 * - Uygulamayı tanıtan bir User-Agent gönderilir (NOMINATIM_USER_AGENT).
 * - Sunucu genelinde saniyede en çok bir istek atılır. Sıra 2 saniyede gelmezse istek beklemez,
 *   429 döner: böylece yoğunlukta PHP işçileri kilit beklerken tükenmez.
 * - Aynı IP'den dakikada en çok 20 arama.
 * - Sonuçlar bir gün önbellekte tutulur; aynı arama tekrar sorulmaz.
 * - Arayüz yazarken değil, kullanıcı aramayı gönderdiğinde sorar (otomatik tamamlama yok).
 *
 * GOOGLE_MAPS_API_KEY tanımlıysa Google Places Text Search de kullanılabilir.
 */
final class PlaceController
{
    private const CACHE_TTL = 86_400;
    private const TIMEOUT = 8;
    private const MAX_WAIT = 2.0;
    private const PER_IP_PER_MINUTE = 20;

    public function search(): void
    {
        if (!RateLimit::allow('search', self::PER_IP_PER_MINUTE)) {
            return;
        }
        $q = trim(preg_replace('/\s+/u', ' ', (string) ($_GET['q'] ?? '')));
        if (mb_strlen($q) < 3 || mb_strlen($q) > 200) {
            Json::error(400, 'invalid_query', 'Arama 3–200 karakter olmalı');
            return;
        }

        $googleKey = Config::get('GOOGLE_MAPS_API_KEY');
        $provider = strtolower((string) ($_GET['provider'] ?? ''));
        if ($provider !== 'google' && $provider !== 'osm') {
            $provider = $googleKey ? 'google' : 'osm';
        }
        if ($provider === 'google' && !$googleKey) {
            Json::error(400, 'google_not_configured', 'Google araması için GOOGLE_MAPS_API_KEY tanımlı değil');
            return;
        }

        try {
            $items = $provider === 'google' ? $this->google($q, $googleKey) : $this->nominatim($q);
            Json::send(['items' => $items, 'count' => count($items), 'provider' => $provider]);
        } catch (BusyException) {
            header('Retry-After: 2');
            Json::error(429, 'busy', 'Arama hizmeti şu an yoğun; birkaç saniye sonra yeniden dene.');
        } catch (RuntimeException $e) {
            error_log('[pafta] yer araması: ' . $e->getMessage());
            Json::error(502, 'upstream_failure', Config::debug() ? $e->getMessage() : null);
        }
    }

    /** @return list<array<string, mixed>> */
    private function google(string $q, string $key): array
    {
        $url = 'https://maps.googleapis.com/maps/api/place/textsearch/json?' . http_build_query([
            'query' => $q,
            'language' => 'tr',
            'region' => 'tr',
            'key' => $key,
        ]);
        $data = json_decode($this->get($url, []), true);
        if (!is_array($data)) {
            throw new RuntimeException('google: geçersiz JSON');
        }
        $status = $data['status'] ?? 'UNKNOWN';
        if (!in_array($status, ['OK', 'ZERO_RESULTS'], true)) {
            throw new RuntimeException('google: ' . ($data['error_message'] ?? $status));
        }

        return array_map(static fn (array $r) => [
            'name' => $r['name'] ?? '',
            'address' => $r['formatted_address'] ?? ($r['vicinity'] ?? ''),
            'lat' => $r['geometry']['location']['lat'] ?? null,
            'lng' => $r['geometry']['location']['lng'] ?? null,
            'place_id' => $r['place_id'] ?? null,
            'provider' => 'google',
        ], array_slice($data['results'] ?? [], 0, 10));
    }

    /** @return list<array<string, mixed>> */
    private function nominatim(string $q): array
    {
        $cacheFile = Config::cacheDir() . '/osm-' . sha1(mb_strtolower($q)) . '.json';
        if (is_file($cacheFile) && filemtime($cacheFile) > time() - self::CACHE_TTL) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
            'q' => $q,
            'format' => 'jsonv2',
            'limit' => 10,
            'accept-language' => 'tr',
            'countrycodes' => Config::get('NOMINATIM_COUNTRIES', 'tr'),
        ]);

        $json = $this->throttled(fn () => $this->get($url, [
            'User-Agent: ' . Config::get('NOMINATIM_USER_AGENT', 'Pafta/0.1 (+https://github.com/AliZafer0/pafta)'),
            'Accept: application/json',
        ]));
        $rows = json_decode($json, true);
        if (!is_array($rows)) {
            throw new RuntimeException('nominatim: geçersiz JSON');
        }

        $items = array_map(static function (array $r): array {
            $display = (string) ($r['display_name'] ?? '');
            $name = (string) ($r['name'] ?? '');
            if ($name === '') {
                $name = trim(explode(',', $display)[0]);
            }
            return [
                'name' => $name,
                'address' => $display,
                'lat' => isset($r['lat']) ? (float) $r['lat'] : null,
                'lng' => isset($r['lon']) ? (float) $r['lon'] : null,
                'place_id' => ($r['osm_type'] ?? '') . ':' . ($r['osm_id'] ?? ''),
                'provider' => 'osm',
            ];
        }, $rows);

        @file_put_contents($cacheFile, json_encode($items, JSON_UNESCAPED_UNICODE), LOCK_EX);
        if (mt_rand(1, 100) === 1) {
            foreach (glob(Config::cacheDir() . '/osm-*.json') ?: [] as $old) {
                if (@filemtime($old) < time() - self::CACHE_TTL) {
                    @unlink($old);
                }
            }
        }
        return $items;
    }

    /**
     * Nominatim'e saniyede en çok bir istek. Kilit beklenmez, kısa aralıklarla denenir;
     * toplam bekleme MAX_WAIT'i aşacaksa BusyException atılır.
     */
    private function throttled(callable $request): string
    {
        $lock = fopen(Config::cacheDir() . '/nominatim.lock', 'c+');
        if ($lock === false) {
            throw new RuntimeException('kilit dosyası açılamadı');
        }
        $deadline = microtime(true) + self::MAX_WAIT;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($lock);
                throw new BusyException();
            }
            usleep(100_000);
        }
        try {
            $last = (float) stream_get_contents($lock);
            $wait = $last + 1.0 - microtime(true);
            if ($wait > 0) {
                if (microtime(true) + $wait > $deadline) {
                    throw new BusyException();
                }
                usleep((int) ceil($wait * 1_000_000));
            }
            try {
                return $request();
            } finally {
                ftruncate($lock, 0);
                rewind($lock);
                fwrite($lock, (string) microtime(true));
                fflush($lock);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param list<string> $headers */
    private function get(string $url, array $headers): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($body === false) {
                throw new RuntimeException('istek başarısız: ' . $error);
            }
        } else {
            $context = stream_context_create(['http' => [
                'timeout' => self::TIMEOUT,
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
            ]]);
            $body = @file_get_contents($url, false, $context);
            if ($body === false) {
                throw new RuntimeException('istek başarısız');
            }
            $status = (int) (preg_match('#^HTTP/\S+ (\d{3})#', $http_response_header[0] ?? '', $m) ? $m[1] : 0);
        }
        if ($status >= 400) {
            throw new RuntimeException('yukarı akış HTTP ' . $status);
        }
        return (string) $body;
    }
}
