<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * Sign-in detection, the npm package's rules in PHP: a middleware (or guard)
 * counts as sign-in when it is named like it (`auth`, `RequireAuth`,
 * `VerifyToken`, `jwt.auth`...), when its code reads the Authorization header or
 * an X-...-Key header, or when it turns requests away with 401/403. An
 * X-...-Key header gives an API key with that header, Basic gives HTTP Basic,
 * the rest a bearer token. It only adds `security` to the document: nothing
 * here runs at request time.
 *
 * The `detect_auth` option: true (default), false (off), or a list of extra
 * middleware names, class names or /regex/ patterns that count as sign-in.
 *
 * @internal
 */
final class Auth
{
    private const NAME = '/auth(?!or(?!i[sz]))|protect|guard|jwt|passport|sanctum|bearer|apikey|loggedin|signedin|require(?:user|login|signin|admin|role|permission|session)|ensure(?:user|login|admin|token|key)|isadmin|verify(?:token|user|key|session|jwt|apikey)|check(?:token|jwt|user|key|admin|role|permission|scope|client)|validate(?:token|key|jwt)/';
    private const NOT = '/limit|rate|throttle|logger|logging|cors|helmet|csrf|xsrf|swastikcodes|servedocs|swagger|docs|static|parser|compress|cache|cookie|trim|convert|trust|maintenance|bindings|postsize|stateful|precognitive|encrypt|redirectifauthenticated|guest|frontend|locale|etag/';
    private const SRC_AUTH = '/->\s*bearerToken\s*\(|(?:header|get|getHeaderLine|getHeader|hasHeader|has)\s*\(\s*[\'"]authorization[\'"]|\$_SERVER\s*\[\s*[\'"](?:HTTP_AUTHORIZATION|PHP_AUTH_USER)[\'"]|\bJWT::decode\s*\(|\bAuth::(?:check|guard|user|authenticate|onceBasic|basic)\s*\(|\bauth\s*\(\s*[^)]*\)\s*->\s*(?:check|user|authenticate|guest)\s*\(|->\s*isGranted\s*\(|->\s*denyAccessUnlessGranted\s*\(/i';
    private const SRC_KEY = '/(?:header|get|getHeaderLine|getHeader|hasHeader|has)\s*\(\s*[\'"](x-[a-z0-9-]*key)[\'"]|\$_SERVER\s*\[\s*[\'"]HTTP_(X_[A-Z0-9_]*KEY)[\'"]/i';
    private const SRC_BASIC = '/[\'"]Basic\s|PHP_AUTH_USER|getUserInfo\s*\(|onceBasic|Auth::basic|WWW-Authenticate[\'"]\s*(?:,|=>)\s*[\'"]Basic/i';
    private const SRC_REJECT = '/\babort\s*\(\s*40[13]\b|\babort_(?:if|unless)\s*\([^;]*,\s*40[13]\b|HTTP_(?:UNAUTHORIZED|FORBIDDEN)\b|withStatus\s*\(\s*40[13]\b|setStatusCode\s*\(\s*40[13]\b|http_response_code\s*\(\s*40[13]\b|\b(?:Unauthori[sz]ed|Unauthenticated|NotAuthenticated|Authentication|AccessDenied|Forbidden)(?:Http)?Exception\b|\b(?:json|Response|JsonResponse)\s*\([^;]*,\s*40[13]\s*[,)]/';
    /** Sign-in itself: a login/register/token route stays public even behind an auth library. */
    private const SIGN_IN_PATH = '~/(?:login|log-in|signin|sign-in|signup|sign-up|register|token|refresh|oauth|auth/callback|password/(?:forgot|reset|email))(?:/[^/]*)?$~i';

    /** @var array<string, string|false> */
    private static array $cache = [];

    /** Is detection on? */
    public static function enabled(mixed $detect): bool
    {
        return $detect !== false && $detect !== 0 && $detect !== '0';
    }

    public static function isSignInPath(string $path): bool
    {
        return (bool) preg_match(self::SIGN_IN_PATH, $path);
    }

    /** Is $name one of the names or patterns given in detect_auth? */
    public static function isExtra(string $name, mixed $detect): bool
    {
        if (!is_array($detect) || $name === '') {
            return false;
        }
        $short = substr($name, (int) strrpos('\\' . $name, '\\'));
        foreach ($detect as $d) {
            if (!is_string($d) || $d === '') {
                continue;
            }
            if (preg_match('#^([/!%]).+\1[imsxu]*$#s', $d)) {
                if (@preg_match($d, $name) || @preg_match($d, $short)) {
                    return true;
                }
            } elseif (strcasecmp($d, $name) === 0 || strcasecmp($d, $short) === 0 || strcasecmp(ltrim($d, '\\'), ltrim($name, '\\')) === 0) {
                return true;
            }
        }

        return false;
    }

    /** By name only: "auth", "jwt.auth", "RequireApiKey", "App\Http\Middleware\VerifyToken" → a scheme, or null. */
    public static function ofName(string $name): ?string
    {
        $short = substr($name, (int) strrpos('\\' . $name, '\\'));
        $flat = strtolower(preg_replace('/[^A-Za-z]/', '', $short) ?? '');
        if ($flat === '' || !preg_match(self::NAME, $flat) || preg_match(self::NOT, $flat)) {
            return null;
        }
        if (str_contains($flat, 'apikey')) {
            return 'apiKey:header:X-API-Key';
        }

        return str_contains($flat, 'basic') ? 'basic' : 'bearer';
    }

    /**
     * By code: what the source reads. $guard: it is a middleware, so turning requests
     * away with 401/403 counts too (a handler may answer 401 to a wrong password).
     */
    public static function ofSource(string $src, bool $guard): ?string
    {
        if ($src === '') {
            return null;
        }
        if (preg_match(self::SRC_KEY, $src, $m)) {
            $h = ($m[1] ?? '') !== '' ? $m[1] : strtolower(str_replace('_', '-', $m[2]));

            return 'apiKey:header:' . self::headerCase($h);
        }
        $reads = (bool) preg_match(self::SRC_AUTH, $src);
        $rejects = $guard && preg_match(self::SRC_REJECT, $src);
        if (!$reads && !$rejects) {
            return null;
        }

        return preg_match(self::SRC_BASIC, $src) ? 'basic' : 'bearer';
    }

    /**
     * A middleware as the framework keeps it: an alias or class name ('auth:sanctum',
     * App\Http\Middleware\RequireApiKey::class), an object, a closure or [object, 'method'].
     * $class: the class an alias resolves to, when the framework says.
     */
    public static function ofMiddleware(mixed $mw, mixed $detect, ?string $class = null): ?string
    {
        if (!self::enabled($detect)) {
            return null;
        }
        $name = '';
        $fns = [];
        if (is_string($mw)) {
            $name = explode(':', $mw, 2)[0];
            $class ??= class_exists($name) ? $name : null;
        } elseif ($mw instanceof \Closure) {
            try {
                $fns[] = new \ReflectionFunction($mw);
            } catch (\Throwable) {
            }
        } elseif (is_object($mw)) {
            $class = get_class($mw);
        } elseif (is_array($mw) && count($mw) === 2 && is_string($mw[1])) {
            $name = $mw[1];
            try {
                $fns[] = new \ReflectionMethod($mw[0], $mw[1]);
            } catch (\Throwable) {
            }
        }
        $key = $name . '|' . ($class ?? '') . '|' . (is_array($detect) ? md5(serialize($detect)) : '') . ($fns ? '|' . spl_object_id($fns[0]) . ($fns[0]->getFileName() ?: '') . $fns[0]->getStartLine() : '');
        if ($fns === [] && isset(self::$cache[$key])) {
            return self::$cache[$key] ?: null;
        }
        $out = null;
        foreach (array_filter([$name, $class]) as $n) {
            if (self::isExtra($n, $detect)) {
                $out = self::ofName($n) ?? 'bearer';
                break;
            }
        }
        if ($out === null && $class !== null && !str_contains($class, '@anonymous')) {
            foreach (['handle', 'process', '__invoke', 'authenticate', 'supports'] as $m) {
                if (method_exists($class, $m)) {
                    try {
                        $fns[] = new \ReflectionMethod($class, $m);
                    } catch (\Throwable) {
                    }
                }
            }
        }
        $src = '';
        foreach ($fns as $fn) {
            $src .= Source::of($fn) . "\n";
        }
        $byName = $out ?? ($name !== '' ? self::ofName($name) : null) ?? ($class !== null ? self::ofName($class) : null);
        $flat = strtolower(preg_replace('/[^A-Za-z]/', '', substr((string) ($class ?? $name), (int) strrpos('\\' . ($class ?? $name), '\\'))) ?? '');
        $bySource = $flat !== '' && preg_match(self::NOT, $flat) ? null : self::ofSource($src, true);
        if ($bySource !== null && ($byName === null || str_starts_with($bySource, 'apiKey') || $bySource === 'basic')) {
            $out = $bySource;
        } else {
            $out = $byName;
        }
        if ($fns === [] || $class !== null) {
            self::$cache[$key] = $out ?? false;
        }

        return $out;
    }

    /** "x-api-key" → "X-Api-Key"; "X-API-KEY" stays. */
    public static function headerCase(string $h): string
    {
        if (preg_match('/[A-Z]/', $h)) {
            return $h;
        }

        return implode('-', array_map('ucfirst', explode('-', $h)));
    }
}
