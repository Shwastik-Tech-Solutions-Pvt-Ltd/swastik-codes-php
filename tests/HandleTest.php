<?php

declare(strict_types=1);

namespace SwastikCodes\Tests;

use PHPUnit\Framework\TestCase;
use SwastikCodes\Docs;

final class HandleTest extends TestCase
{
    private function docs(array $o = []): Docs
    {
        return new Docs($o + ['config' => false, 'spec' => ['openapi' => '3.0.3', 'info' => ['title' => 'Example Store API', 'version' => '1', 'description' => str_repeat('A long text. ', 100)], 'paths' => new \stdClass()]]);
    }

    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(Docs::assetDir() . '/manifest.json'), true);
    }

    public function testPages(): void
    {
        $d = $this->docs();
        self::assertNull($d->handle('GET', '/products'));
        self::assertNull($d->handle('POST', '/swc/docs'));
        $r = $d->handle('GET', '/swc');
        self::assertSame(302, $r->status);
        self::assertSame('swc/docs', $r->headers['location']);
        self::assertSame('docs', $d->handle('GET', '/swc/')->headers['location']);
        $r = $d->handle('GET', '/swc/docs/');
        self::assertSame([301, '../docs'], [$r->status, $r->headers['location']]);
        $r = $d->handle('GET', '/swc/collection');
        self::assertSame(200, $r->status);
        self::assertSame('no-cache', $r->headers['cache-control']);
        self::assertStringContainsString("script-src 'self'", $r->headers['content-security-policy']);
        self::assertStringContainsString('<title>Example Store API · Collection</title>', $r->body);
        self::assertStringContainsString('<script src="_swc/' . self::manifest()['js'] . '"></script>', $r->body);
        self::assertNull($d->handle('HEAD', '/swc/docs')->body);
        self::assertArrayNotHasKey('content-security-policy', $this->docs(['csp' => false])->handle('GET', '/swc/docs')->headers);
    }

    public function testOpenApiJson(): void
    {
        $d = $this->docs();
        $r = $d->handle('GET', '/swc/openapi.json', ['Origin' => 'https://swastik.codes']);
        self::assertSame('https://swastik.codes', $r->headers['access-control-allow-origin']);
        self::assertMatchesRegularExpression('/^"[\w-]{22}"$/', $r->headers['etag']);
        self::assertSame('Example Store API', json_decode($r->body)->info->title);
        self::assertSame(304, $d->handle('GET', '/swc/openapi.json', ['if-none-match' => $r->headers['etag']])->status);
        $gz = $d->handle('GET', '/swc/openapi.json', ['accept-encoding' => 'gzip, deflate']);
        self::assertSame('gzip', $gz->headers['content-encoding']);
        self::assertSame($r->body, gzdecode($gz->body));
        self::assertArrayNotHasKey('access-control-allow-origin', $d->handle('GET', '/swc/openapi.json', ['origin' => 'https://example.com'])->headers);
        $pre = $d->handle('OPTIONS', '/swc/openapi.json', ['origin' => 'https://swastik.codes']);
        self::assertSame([204, 'GET, HEAD', 'true'], [$pre->status, $pre->headers['access-control-allow-methods'], $pre->headers['access-control-allow-private-network']]);
    }

    public function testAssets(): void
    {
        $m = self::manifest();
        $d = $this->docs();
        $r = $d->handle('GET', '/swc/_swc/' . $m['js'], ['accept-encoding' => 'gzip, br']);
        self::assertSame('br', $r->headers['content-encoding']);
        self::assertSame('public, max-age=31536000, immutable', $r->headers['cache-control']);
        $r = $d->handle('GET', '/swc/_swc/' . $m['css'], ['accept-encoding' => 'gzip']);
        self::assertSame(file_get_contents(Docs::assetDir() . '/' . $m['css']), gzdecode($r->body));
        $r = $d->handle('GET', '/swc/_swc/' . $m['logo']);
        self::assertSame('public, max-age=86400', $r->headers['cache-control']);
        self::assertSame(404, $d->handle('GET', '/swc/_swc/nope.js')->status);
        self::assertSame(404, $d->handle('GET', '/swc/_swc/../composer.json')->status);
    }

    public function testRootPrefix(): void
    {
        $d = $this->docs(['prefix' => '/']);
        self::assertSame(200, $d->handle('GET', '/docs')->status);
        self::assertSame(200, $d->handle('GET', '/openapi.json')->status);
        self::assertNull($d->handle('GET', '/'));
        self::assertNull($d->handle('GET', '/products'));
    }

    public function testConfigFile(): void
    {
        $dir = sys_get_temp_dir() . '/swc-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/swastik-codes.json", '{"title": "From the file", "theme": {"palette": "forest"}}');
        try {
            $doc = $this->docs(['config' => null, 'base_path' => $dir])->document();
            self::assertSame('From the file', $doc['info']['title']);
            self::assertSame(['palette' => 'forest'], $doc['x-swc']);
        } finally {
            unlink("{$dir}/swastik-codes.json");
            rmdir($dir);
        }
    }
}
