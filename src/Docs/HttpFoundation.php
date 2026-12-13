<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Symfony HttpFoundation (Laravel and Symfony) ↔ the core.
 *
 * @internal
 */
final class HttpFoundation
{
    public static function handle(\SwastikCodes\Docs $docs, Request $request): ?Response
    {
        $path = $request->getPathInfo();

        return $docs->handle($request->getMethod(), rawurldecode($path), $request->headers->all(), $request->getBaseUrl() . $path);
    }

    public static function toResponse(Response $r): SymfonyResponse
    {
        // HttpFoundation reorders Cache-Control and adds "private" to it; the pages'
        // headers must go out exactly as the other packages send them.
        $bag = new class() extends ResponseHeaderBag {
            public function set(string $key, string|array|null $values, bool $replace = true): void
            {
                parent::set($key, $values, $replace);
                if (strtolower(strtr($key, '_', '-')) === 'cache-control' && $values !== null) {
                    $this->headers['cache-control'] = (array) $values;
                }
            }
        };
        foreach ($r->headers as $k => $v) {
            $bag->set(Response::headerCase($k), $v);
        }
        if (self::bagInConstructor()) {
            return new SymfonyResponse($r->body ?? '', $r->status, $bag); // HttpFoundation 8.1+
        }
        $res = new SymfonyResponse($r->body ?? '', $r->status);
        $res->headers = $bag;

        return $res;
    }

    private static function bagInConstructor(): bool
    {
        static $yes = null;
        if ($yes === null) {
            $type = (new \ReflectionMethod(SymfonyResponse::class, '__construct'))->getParameters()[2]?->getType();
            $yes = $type !== null && str_contains((string) $type, 'ResponseHeaderBag');
        }

        return $yes;
    }
}
