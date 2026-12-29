<?php

declare(strict_types=1);

use Pafta\Auth\Auth;
use Pafta\Config;
use Pafta\Controllers\AuthController;
use Pafta\Controllers\ExportController;
use Pafta\Controllers\HomeController;
use Pafta\Controllers\ImportController;
use Pafta\Controllers\KeyController;
use Pafta\Controllers\PlaceController;
use Pafta\Controllers\ShareController;
use Pafta\Controllers\ZoneController;
use Pafta\Router;

require dirname(__DIR__) . '/vendor/autoload.php';

// PHP yerleşik sunucusu: var olan statik dosyaları kendisi sunsun.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

Config::load(dirname(__DIR__));

$router = new Router();

$router->get('/', [HomeController::class, 'index']);

$router->get('/api/v1/zones', [ZoneController::class, 'index']);
// export, {id}'den önce: yoksa "export" kimlik sanılır.
$router->get('/api/v1/zones/export', [ExportController::class, 'download']);
$router->get('/api/v1/zones/{id}', [ZoneController::class, 'show']);
$router->get('/api/v1/zones/{id}/intersections', [ZoneController::class, 'intersectionsOf']);
$router->post('/api/v1/zones', [ZoneController::class, 'store']);
$router->post('/api/v1/zones/import', [ImportController::class, 'store']);
$router->post('/api/v1/zones/intersections', [ZoneController::class, 'intersections']);
$router->put('/api/v1/zones/{id}', [ZoneController::class, 'update']);
$router->delete('/api/v1/zones/{id}', [ZoneController::class, 'destroy']);
$router->delete('/api/v1/zones', [ZoneController::class, 'destroyMany']);
$router->get('/api/v1/zones/{id}/share', [ShareController::class, 'status']);
$router->post('/api/v1/zones/{id}/share', [ShareController::class, 'create']);
$router->delete('/api/v1/zones/{id}/share', [ShareController::class, 'revoke']);
$router->get('/api/v1/shared/{token}', [ShareController::class, 'show']);
$router->get('/s/{token}', [ShareController::class, 'page']);

$router->get('/api/v1/places', [PlaceController::class, 'search']);

$router->get('/api/v1/auth/me', [AuthController::class, 'me']);
$router->post('/api/v1/auth/register', [AuthController::class, 'register']);
$router->post('/api/v1/auth/login', [AuthController::class, 'login']);
$router->post('/api/v1/auth/logout', [AuthController::class, 'logout']);

$router->get('/api/v1/keys', [KeyController::class, 'index']);
$router->post('/api/v1/keys', [KeyController::class, 'store']);
$router->delete('/api/v1/keys/{id}', [KeyController::class, 'destroy']);

// API anahtarlı istek: geçersiz anahtar, yalnız okuma anahtarıyla yazma ve anahtarla hesap işlemleri burada durur.
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
// Yol, yönlendiricinin eşleştirdiği biçimde (yüzde kodları çözülmüş) denetlenir.
if (!Auth::gate($method, rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?: '/')))) {
    return;
}
$router->dispatch($method, $uri);
