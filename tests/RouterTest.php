<?php

declare(strict_types=1);

namespace Pafta\Tests;

use Pafta\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->get('/api/v1/zones', 'strlen');
        $this->router->get('/api/v1/zones/{id}', 'strlen');
        $this->router->put('/api/v1/zones/{id}', 'strlen');
        $this->router->delete('/api/v1/zones/{id}', 'strlen');
    }

    public function testMatchesPathParametersAndIgnoresQueryString(): void
    {
        $m = $this->router->match('GET', '/api/v1/zones/42?x=1');
        self::assertSame(200, $m['status']);
        self::assertSame(['id' => '42'], $m['params']);
    }

    public function testHeadIsTreatedAsGet(): void
    {
        self::assertSame(200, $this->router->match('HEAD', '/api/v1/zones')['status']);
    }

    public function testUnknownPathIs404(): void
    {
        self::assertSame(404, $this->router->match('GET', '/yok')['status']);
        self::assertSame(404, $this->router->match('GET', '/api/v1/zones/1/2')['status']);
    }

    public function testWrongMethodIs405WithAllowList(): void
    {
        $m = $this->router->match('POST', '/api/v1/zones/7');
        self::assertSame(405, $m['status']);
        self::assertEqualsCanonicalizing(['GET', 'PUT', 'DELETE'], $m['allow']);
    }
}
