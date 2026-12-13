<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Symfony;

use SwastikCodes\Docs\Auth;
use SwastikCodes\Docs\Handler;
use Symfony\Component\Routing\RouterInterface;

/**
 * Symfony's routes → the builder's routes: path, methods, controller, #[Doc],
 * #[MapRequestPayload] / #[MapQueryString] DTOs, typed and \d+ path parameters,
 * the fields the controller reads, the returned class, the statuses it answers,
 * and sign-in from #[IsGranted], security.yaml access_control and the firewall's
 * authenticators.
 *
 * @internal
 */
final class RouteReader
{
    /**
     * @param array{infer?: bool, detect?: mixed} $flags see Docs::flags()
     * @param object|null $accessMap   security.access_map (Symfony\Component\Security\Http\AccessMapInterface): access_control
     * @param object|null $firewallMap security.firewall.map (SecurityBundle FirewallMap): the firewall's authenticators
     * @return list<array<string, mixed>>
     */
    public static function routes(RouterInterface $router, array $flags = [], ?object $accessMap = null, ?object $firewallMap = null): array
    {
        $out = [];
        $detect = $flags['detect'] ?? true;
        $detectOn = Auth::enabled($detect);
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
                $found = $controller !== null ? Handler::describe($controller, strtolower($m), $path, null, $flags) : [];
                if ($pathTypes) {
                    $found['request']['path'] = ($found['request']['path'] ?? []) + $pathTypes;
                }
                if ($detectOn) {
                    $request = self::sampleRequest($route, $m);
                    $scheme = self::schemeOf($firewallMap, $request, $detect);
                    $auth = self::authOf($controller);
                    if ($auth === null) {
                        $auth = self::accessControl($accessMap, $request);
                    }
                    if ($auth === null && isset($found['auth'])) {
                        $auth = str_starts_with((string) $found['auth'], 'apiKey') ? $found['auth'] : 'bearer'; // denyAccessUnlessGranted() in the controller
                    }
                    unset($found['auth']);
                    if ($scheme === false) {
                        $auth = null; // security: false on this firewall
                    } elseif ($auth === 'bearer' && is_string($scheme)) {
                        $auth = $scheme;
                    }
                    if ($auth !== null) {
                        $r['auth'] = $auth;
                    }
                } else {
                    unset($found['auth']);
                }
                $out[] = $r + $found;
            }
        }

        return $out;
    }

    /** #[IsGranted('ROLE_USER')] (or the old #[Security]) on the method or its class. */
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
                    $what = $args[0] ?? $args['attribute'] ?? '';
                    $what = is_string($what) ? $what : '';

                    return in_array($what, ['PUBLIC_ACCESS', 'IS_AUTHENTICATED_ANONYMOUSLY'], true) ? 'none' : 'bearer';
                }
            }
        }

        return null;
    }

    /** A request for the route, to ask the access map and the firewall map about it. */
    private static function sampleRequest(\Symfony\Component\Routing\Route $route, string $method): ?object
    {
        if (!class_exists('Symfony\Component\HttpFoundation\Request')) {
            return null;
        }
        $path = preg_replace_callback('/\{(\w+)[^}]*\}/', static fn ($m) => is_string($d = $route->getDefault($m[1])) && $d !== '' ? $d : '1', $route->getPath()) ?? $route->getPath();
        $host = $route->getHost() !== '' && !str_contains($route->getHost(), '{') ? $route->getHost() : 'localhost';
        $scheme = in_array('https', $route->getSchemes(), true) ? 'https' : 'http';
        try {
            return \Symfony\Component\HttpFoundation\Request::create($scheme . '://' . $host . $path, $method);
        } catch (\Throwable) {
            return null;
        }
    }

    /** access_control: roles other than PUBLIC_ACCESS → signed in; PUBLIC_ACCESS → 'none'. */
    private static function accessControl(?object $accessMap, ?object $request): ?string
    {
        if ($accessMap === null || $request === null || !method_exists($accessMap, 'getPatterns')) {
            return null;
        }
        try {
            [$attributes] = $accessMap->getPatterns($request);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($attributes) || $attributes === []) {
            return null;
        }
        foreach ($attributes as $a) {
            if (is_string($a) && in_array($a, ['PUBLIC_ACCESS', 'IS_AUTHENTICATED_ANONYMOUSLY'], true)) {
                return 'none';
            }
        }

        return 'bearer';
    }

    /**
     * How the firewall in front of the request signs in: http_basic → basic, a custom
     * authenticator reading an X-...-Key header → that API key, access_token / jwt /
     * the rest → bearer. false: the firewall has `security: false`. null: no firewall.
     */
    private static function schemeOf(?object $firewallMap, ?object $request, mixed $detect): string|false|null
    {
        if ($firewallMap === null || $request === null || !method_exists($firewallMap, 'getFirewallConfig')) {
            return null;
        }
        try {
            $config = $firewallMap->getFirewallConfig($request);
        } catch (\Throwable) {
            return null;
        }
        if ($config === null) {
            return null;
        }
        if (method_exists($config, 'isSecurityEnabled') && !$config->isSecurityEnabled()) {
            return false;
        }
        $keys = method_exists($config, 'getAuthenticators') ? (array) $config->getAuthenticators() : [];
        $basic = false;
        $bearer = false;
        foreach ($keys as $k) {
            if (!is_string($k)) {
                continue;
            }
            if ($k === 'http_basic' || $k === 'http_basic_ldap') {
                $basic = true;
            } elseif (in_array($k, ['access_token', 'jwt', 'oauth2', 'json_login', 'json_login_ldap', 'login_link', 'remote_user', 'x509', 'form_login', 'form_login_ldap', 'login_throttling', 'remember_me'], true)) {
                $bearer = $bearer || in_array($k, ['access_token', 'jwt', 'oauth2'], true);
            } elseif (class_exists($k)) {
                $a = Auth::ofMiddleware($k, $detect);
                if ($a !== null && $a !== 'bearer') {
                    return $a;
                }
                $bearer = true;
            }
        }
        if ($bearer) {
            return 'bearer';
        }

        return $basic ? 'basic' : null;
    }
}
