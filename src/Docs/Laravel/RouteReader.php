<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Laravel;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use SwastikCodes\Docs\Handler;

/**
 * Laravel's routes → the builder's routes: path, methods, controller name, #[Doc],
 * FormRequest rules (body or query), typed parameters, the returned class and the
 * auth middleware in front of each route.
 *
 * @internal
 */
final class RouteReader
{
    private const SKIP_NAMES = '/^(ignition|debugbar|telescope|horizon|pulse|livewire|sanctum\.csrf-cookie|storage\.local|boost|l5-swagger)\b/';

    /** @return list<array<string, mixed>> */
    public static function routes(Router $router, $app = null): array
    {
        $out = [];
        $rules = static function (string $class) use ($app): ?array {
            try {
                $req = $class::createFrom($app !== null ? $app['request'] : \Illuminate\Http\Request::capture());
                if ($app !== null) {
                    $req->setContainer($app);
                }
                if (!method_exists($req, 'rules')) {
                    return null;
                }
                $r = $app !== null ? $app->call([$req, 'rules']) : $req->rules();

                return is_array($r) ? $r : null;
            } catch (\Throwable) {
                return null;
            }
        };
        /** @var Route $route */
        foreach ($router->getRoutes()->getRoutes() as $route) {
            $uri = '/' . ltrim($route->uri(), '/');
            $name = (string) $route->getName();
            if (preg_match('~^/_~', $uri) || ($name !== '' && preg_match(self::SKIP_NAMES, $name))) {
                continue;
            }
            $methods = array_map('strtoupper', $route->methods());
            $all = !array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $methods);
            $auth = self::authOf($route);
            $uses = $route->getAction('uses');
            foreach ($all ? ['GET'] : $methods as $m) {
                if (($m === 'HEAD' && in_array('GET', $methods, true)) || $m === 'OPTIONS') {
                    continue;
                }
                $r = ['method' => $m, 'path' => $uri, 'auth' => $auth];
                if ($uses !== null && !is_string($uses) || is_string($uses) && !str_starts_with($uses, 'O:')) {
                    $r += Handler::describe($uses, strtolower($m), $uri, $rules);
                }
                $out[] = $r;
            }
        }

        return $out;
    }

    private static function authOf(Route $route): ?string
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = (array) ($route->getAction('middleware') ?? []);
        }
        $found = null;
        foreach ($middleware as $mw) {
            if (!is_string($mw)) {
                continue;
            }
            $base = strtolower(explode(':', $mw, 2)[0]);
            if ($base === 'auth.basic' || $base === 'auth.basic.once' || str_contains($mw, 'AuthenticateWithBasicAuth')) {
                return 'basic';
            }
            if ($base === 'auth' || $base === 'can' || $base === 'abilities' || $base === 'ability' || str_ends_with($mw, '\Authenticate') || str_contains($mw, 'EnsureFrontendRequestsAreStateful') === false && str_contains($mw, 'Sanctum') && str_contains($mw, 'Authenticate')) {
                $found = 'bearer';
            }
        }

        return $found;
    }
}
