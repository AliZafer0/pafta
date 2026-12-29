<?php

declare(strict_types=1);

namespace Pafta\Controllers;

use Pafta\Auth\ApiKeys;
use Pafta\Auth\Auth;
use Pafta\Database;
use Pafta\Http\Json;
use Pafta\Http\RateLimit;
use Pafta\Http\SameOrigin;

/**
 * API anahtarı yönetimi. Yalnız oturumla (tarayıcıdan giriş yapmış kullanıcı) kullanılır; anahtarla gelen
 * istekleri `Auth::gate()` buraya ulaşmadan 403 ile geri çevirir. Sızan bir anahtar yeni anahtar üretemez.
 *
 *   GET    /api/v1/keys                                   → {"keys": [...], "limit": 10}
 *   POST   /api/v1/keys  {"name", "scope", "days"}        → 201 {"key": "pft_…", ...} (anahtar yalnız burada görünür)
 *   DELETE /api/v1/keys/{id}                              → {"deleted": true}
 */
final class KeyController
{
    private const CREATES_PER_MINUTE = 10;

    public function index(): void
    {
        $u = self::sessionUser();
        if ($u === null) {
            return;
        }
        Json::send(['keys' => (new ApiKeys(Database::connection()))->list($u['id']), 'limit' => ApiKeys::PER_USER]);
    }

    public function store(): void
    {
        if (!SameOrigin::allow()) {
            return;
        }
        $u = self::sessionUser();
        if ($u === null) {
            return;
        }
        $body = Json::body(2048, ['application/json'], 4);
        if ($body === null) {
            Json::error(400, 'invalid_body', 'Gövde JSON nesnesi olmalı: {"name": "...", "scope": "write", "days": 90}.');
            return;
        }
        $name = $body['name'] ?? 'Anahtar';
        $scope = $body['scope'] ?? 'write';
        $days = array_key_exists('days', $body) ? $body['days'] : 90;
        $errors = [];
        if (!is_string($name) || ($name = trim(preg_replace('/\s+/u', ' ', $name) ?? '')) === '' || mb_strlen($name) > 60 || preg_match('/[\p{C}]/u', $name)) {
            $errors['name'] = '1–60 karakterlik bir ad ver.';
        }
        if (!is_string($scope) || !in_array($scope, ApiKeys::SCOPES, true)) {
            $errors['scope'] = 'Kapsam "read" ya da "write" olmalı.';
        }
        if (!in_array($days, ApiKeys::DAYS, true)) {
            $errors['days'] = 'Süre 30, 90, 365 gün ya da null (süresiz) olmalı.';
        }
        if ($errors) {
            Json::error(422, 'validation_failed', null, ['details' => $errors]);
            return;
        }
        if (!RateLimit::allow('keys', self::CREATES_PER_MINUTE)) {
            return;
        }
        $r = (new ApiKeys(Database::connection()))->create($u['id'], $name, $scope, $days);
        if ($r === null) {
            Json::error(409, 'key_limit_reached', 'En çok ' . ApiKeys::PER_USER . ' anahtarın olabilir; önce kullanmadığını sil.');
            return;
        }
        header('Cache-Control: no-store');
        Json::send(['key' => $r['key']] + $r['row'], 201);
    }

    public function destroy(string $id): void
    {
        if (!SameOrigin::allow()) {
            return;
        }
        $u = self::sessionUser();
        if ($u === null) {
            return;
        }
        $n = ctype_digit($id) && strlen($id) < 19 ? (int) $id : 0;
        if ($n < 1 || !(new ApiKeys(Database::connection()))->delete($u['id'], $n)) {
            Json::error(404, 'not_found', 'Anahtar bulunamadı.');
            return;
        }
        Json::send(['deleted' => true]);
    }

    /** @return array{id: int, username: string, created_at: string}|null */
    private static function sessionUser(): ?array
    {
        $u = Auth::user();
        if ($u === null || Auth::apiKey() !== null) {
            Json::error(401, 'login_required', 'API anahtarlarını yönetmek için giriş yap.');
            return null;
        }
        return $u;
    }
}
