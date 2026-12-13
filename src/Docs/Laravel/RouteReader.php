<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Laravel;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use SwastikCodes\Docs\Handler;

/**
 * Laravel's routes → the builder's routes: path, methods, controller name, #[Doc],
 * FormRequest rules (body or query), inline `$request->validate([...])`, the fields
 * the controller reads, typed parameters, the returned class (Eloquent models and
 * API resources too), the statuses it answers and the sign-in middleware in front of
 * each route.
 *
 * @internal
 */
final class RouteReader
{
    private const SKIP_NAMES = '/^(ignition|debugbar|telescope|horizon|pulse|livewire|sanctum\.csrf-cookie|storage\.local|boost|l5-swagger)\b/';

    /**
     * @param array{infer?: bool, detect?: mixed} $flags see Docs::flags()
     * @return list<array<string, mixed>>
     */
    public static function routes(Router $router, $app = null, array $flags = []): array
    {
        $out = [];
        $detect = $flags['detect'] ?? true;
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
            $auth = \SwastikCodes\Docs\Auth::enabled($detect) ? self::authOf($route, $router, $detect, $uri) : null;
            $uses = $route->getAction('uses');
            foreach ($all ? ['GET'] : $methods as $m) {
                if (($m === 'HEAD' && in_array('GET', $methods, true)) || $m === 'OPTIONS') {
                    continue;
                }
                $r = ['method' => $m, 'path' => $uri];
                if ($auth !== null) {
                    $r['auth'] = $auth;
                }
                if ($uses !== null && !is_string($uses) || is_string($uses) && !str_starts_with($uses, 'O:')) {
                    $r += Handler::describe($uses, strtolower($m), $uri, $rules, $flags);
                }
                $out[] = $r;
            }
        }

        return $out;
    }

    /**
     * The sign-in in front of a route: its middleware (route, group and controller
     * middleware, with aliases and groups resolved, less withoutMiddleware()):
     * auth, auth:sanctum, auth:api (Passport), auth.basic, can:, abilities, scopes,
     * jwt.auth, a class named like sign-in, or one whose handle() reads the
     * Authorization or an X-...-Key header or aborts with 401/403. `guest` keeps it public.
     *
     * @return string|null 'bearer', 'basic', 'apiKey:header:X-Api-Key' or 'none'
     */
    public static function authOf(Route $route, ?Router $router = null, mixed $detect = true, string $uri = ''): ?string
    {
        try {
            $middleware = $route->gatherMiddleware();
        } catch (\Throwable) {
            $middleware = (array) ($route->getAction('middleware') ?? []);
        }
        try {
            $excluded = $route->excludedMiddleware();
        } catch (\Throwable) {
            $excluded = [];
        }
        $aliases = [];
        $groups = [];
        if ($router !== null) {
            try {
                $aliases = $router->getMiddleware();
                $groups = $router->getMiddlewareGroups();
            } catch (\Throwable) {
            }
        }
        // groups expanded (a group may name other groups), aliases kept with their class
        $list = [];
        $expand = static function (array $items, int $depth) use (&$expand, &$list, $groups): void {
            foreach ($items as $mw) {
                if (!is_string($mw)) {
                    if (is_object($mw)) {
                        $list[] = $mw;
                    }
                    continue;
                }
                if (isset($groups[$mw]) && $depth < 5) {
                    $expand((array) $groups[$mw], $depth + 1);
                    continue;
                }
                $list[] = $mw;
            }
        };
        $expand((array) $middleware, 0);
        $found = null;
        foreach ($list as $mw) {
            if (is_string($mw) && in_array($mw, (array) $excluded, true)) {
                continue;
            }
            $base = is_string($mw) ? explode(':', $mw, 2)[0] : '';
            $arg = is_string($mw) && str_contains($mw, ':') ? explode(':', $mw, 2)[1] : '';
            $class = is_string($mw) ? ($aliases[$base] ?? (class_exists($base) ? $base : null)) : get_class($mw);
            $class = is_string($class) ? $class : null;
            if (is_string($mw) && (in_array($base, (array) $excluded, true) || ($class !== null && in_array($class, (array) $excluded, true)))) {
                continue;
            }
            $lower = strtolower($base);
            if ($lower === 'guest' || ($class !== null && str_ends_with($class, '\RedirectIfAuthenticated'))) {
                return null;
            }
            if ($lower === 'auth.basic' || $lower === 'auth.basic.once' || ($class !== null && (str_contains($class, 'AuthenticateWithBasicAuth') || str_contains($class, 'AuthenticateOnceWithBasicAuth')))) {
                return 'basic';
            }
            if ($class !== null && str_contains($class, 'EnsureFrontendRequestsAreStateful')) {
                continue;
            }
            if (in_array($lower, ['auth', 'auth.session', 'can', 'abilities', 'ability', 'scopes', 'scope', 'client', 'jwt.auth', 'jwt.verify', 'jwt.refresh', 'auth.jwt', 'verified', 'password.confirm', 'role', 'permission', 'role_or_permission'], true)
                || ($class !== null && preg_match('/\\\\(?:Authenticate|Authorize|CheckAbilities|CheckForAnyAbility|CheckScopes|CheckForAnyScope|CheckClientCredentials(?:ForAnyScope)?|EnsureEmailIsVerified|RoleMiddleware|PermissionMiddleware|RoleOrPermissionMiddleware)$/', $class))
                || ($class !== null && (str_contains($class, 'Sanctum') || str_contains($class, 'Passport') || str_contains($class, 'JWTAuth')) && preg_match('/Authenticate|Check|Verify/', $class))) {
                $found ??= 'bearer';
                continue;
            }
            if ($found === null && !\SwastikCodes\Docs\Auth::isSignInPath($uri)) {
                $a = \SwastikCodes\Docs\Auth::ofMiddleware(is_string($mw) ? $base : $mw, $detect, $class);
                if ($a !== null) {
                    $found = $a;
                }
            }
        }

        return $found;
    }
}
