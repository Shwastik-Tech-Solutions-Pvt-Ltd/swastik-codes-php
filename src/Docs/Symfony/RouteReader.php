<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Symfony;

use SwastikCodes\Docs\Handler;
use Symfony\Component\Routing\RouterInterface;

/**
 * Symfony's routes → the builder's routes: path, methods, controller, #[Doc],
 * #[MapRequestPayload] / #[MapQueryString] DTOs, typed and \d+ path parameters,
 * the returned class and #[IsGranted].
 *
 * @internal
 */
final class RouteReader
{
    /** @return list<array<string, mixed>> */
    public static function routes(RouterInterface $router): array
    {
        $out = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            // _profiler, _wdt, _preview_error ...: Symfony's own
            if (str_starts_with((string) $name, '_')) {
                continue;
            }
            $path = $route->getPath();
            $methods = array_map('strtoupper', $route->getMethods()) ?: ['GET'];
            $all = !array_diff(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], $methods);
            $controller = $route->getDefault('_controller');
            if (is_array($controller) && count($controller) === 2) {
                $controller = [$controller[0], $controller[1]];
            }
            $pathTypes = [];
            foreach ($route->compile()->getPathVariables() as $v) {
                $req = $route->getRequirement($v);
                if ($req !== null && preg_match('/^(\\\\d\+|\[0-9\]\+|\[1-9\]\[0-9\]\*|\\\\d\*)$/', $req)) {
                    $pathTypes[$v] = ['schema' => (object) ['type' => 'integer'], 'required' => true];
                }
            }
            foreach ($all ? ['GET'] : $methods as $m) {
                if (($m === 'HEAD' && in_array('GET', $methods, true)) || $m === 'OPTIONS') {
                    continue;
                }
                $r = ['method' => $m, 'path' => $path];
                $found = $controller !== null ? Handler::describe($controller, strtolower($m), $path) : [];
                if ($pathTypes) {
                    $found['request']['path'] = ($found['request']['path'] ?? []) + $pathTypes;
                }
                $auth = self::authOf($controller);
                if ($auth !== null) {
                    $r['auth'] = $auth;
                }
                $out[] = $r + $found;
            }
        }

        return $out;
    }

    private static function authOf(mixed $controller): ?string
    {
        $ref = Handler::reflect($controller);
        if ($ref === null) {
            return null;
        }
        [$fn, $class] = $ref;
        foreach ([$fn, $class] as $where) {
            foreach ($where?->getAttributes() ?? [] as $a) {
                $short = substr($a->getName(), (int) strrpos('\\' . $a->getName(), '\\'));
                if ($short === 'IsGranted' || $short === 'Security') {
                    $args = $a->getArguments();
                    $what = (string) ($args[0] ?? $args['attribute'] ?? '');

                    return in_array($what, ['PUBLIC_ACCESS', 'IS_AUTHENTICATED_ANONYMOUSLY'], true) ? null : 'bearer';
                }
            }
        }

        return null;
    }
}
