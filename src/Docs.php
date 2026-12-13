<?php

declare(strict_types=1);

namespace SwastikCodes;

use SwastikCodes\Docs\Json;
use SwastikCodes\Docs\Merge;
use SwastikCodes\Docs\Response;
use SwastikCodes\Docs\SpecBuilder;

/**
 * Swastik Codes Docs: API documentation (/swc/docs) and a request collection
 * (/swc/collection) served by your own PHP app, read from your routes or from
 * your OpenAPI document.
 *
 * This class is the framework-free core. Laravel (auto-discovered), Symfony
 * (SwastikCodesBundle), Slim and any PSR-15 stack have their own integrations;
 * in plain PHP call Docs::serve() at the top of index.php:
 *
 *     if (\SwastikCodes\Docs::serve(['spec_file' => __DIR__ . '/openapi.json'])) {
 *         return;
 *     }
 */
final class Docs
{
    public const VERSION = '0.3.2';
    public const DEFAULT_PREFIX = '/swc';
    public const CONFIG_FILE = 'swastik-codes.json';

    private const ALLOWED_ORIGINS = ['https://swastik.codes', 'tauri://localhost', 'http://tauri.localhost', 'https://tauri.localhost'];
    private const TYPES = ['js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8', 'svg' => 'image/svg+xml', 'json' => 'application/json'];
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob: https:; connect-src *; font-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";

    /** @var (callable(string): void)|null where warnings go (default: error_log) */
    public static $logger = null;

    private string $prefix;
    private bool $csp;
    /** @var array<string, mixed> */
    private array $options;
    /** @var \Closure(): array{0: \stdClass, 1: string} */
    private \Closure $spec;
    /** @var \Closure(): array{0: \stdClass, 1: string} */
    private \Closure $config;
    /** @var array{key: string, doc: array<string, mixed>}|null */
    private ?array $cache = null;

    /** @var array<string, string>|null */
    private static ?array $manifest = null;
    /** @var array<string, array<string, mixed>> */
    private static array $assets = [];

    /**
     * @param array<string, mixed> $options
     *   prefix       where the pages live: '/swc' (default) gives /swc/docs; '/' gives /docs
     *   spec         your OpenAPI document: an array, a JSON string, an object with toJson() (swagger-php),
     *                or a callable returning one of those. Left out, the document is built from `routes`.
     *   spec_file    a JSON OpenAPI document on disk, read again when it changes
     *   scan         directories for swagger-php (zircote/swagger-php) to scan for #[OA\...] attributes
     *   routes       your routes: a list (or a callable returning one) of ['GET', '/products/{id}', 'getProduct']
     *                or ['method' => ..., 'path' => ..., 'name' => ..., 'handler' => callable, 'meta' => [...]]
     *   config       swastik-codes.json: a path, an array, a JSON string, or false for none.
     *                Default: swastik-codes.json in base_path when it is there.
     *   base_path    your project directory (default: the working directory)
     *   title, version, description  info for a document built from your routes
     *   auth         sign-in for every route: 'bearer', 'basic' or 'apiKey:header:X-Api-Key' (turns detection off)
     *   detect_auth  find sign-in per route (middleware names and code, access_control, #[IsGranted]):
     *                true (default), false, or a list of extra middleware names / class names / '/regex/'
     *   infer_request read each handler's code for the fields it reads, inline `$request->validate([...])`
     *                rules and the statuses it answers: true (default) or false
     *   operations   ['POST /products' => ['summary' => ..., 'body' => Product::class, 'hidden' => true, ...]]
     *   csp          false to leave out the Content-Security-Policy header
     */
    public function __construct(array $options = [])
    {
        $this->options = $options;
        $this->prefix = self::normalizePrefix($options['prefix'] ?? null);
        $this->csp = ($options['csp'] ?? true) !== false;
        $this->spec = $this->specSource();
        $this->config = $this->configSource($options['config'] ?? null);
    }

    /** "swc/", "/swc" or null → "/swc"; "/" → "". */
    public static function normalizePrefix(?string $prefix): string
    {
        $p = '/' . trim($prefix ?? self::DEFAULT_PREFIX, '/');

        return $p === '/' ? '' : $p;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** Plain PHP: answers the current request when it is one of the pages' and returns true. */
    public static function serve(array $options = []): bool
    {
        // Long-running servers call this for every request: keep the instance (and its caches).
        static $last = null, $lastOptions = null;
        if ($last === null || $lastOptions !== $options) {
            $last = new self($options);
            $lastOptions = $options;
        }
        $docs = $last;
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (is_string($v) && str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?? '/'));
        $r = $docs->handle((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $headers, $path);
        if ($r === null) {
            return false;
        }
        $r->emit();

        return true;
    }

    public static function warn(string $msg): void
    {
        $msg = 'swastik-codes: ' . $msg;
        if (self::$logger !== null) {
            (self::$logger)($msg);
        } else {
            error_log($msg);
        }
    }

    /** Your OpenAPI document with swastik-codes.json applied (never changes $spec). */
    public static function mergeSpec(array|\stdClass $spec, array|\stdClass|null $config): \stdClass
    {
        $s = $spec instanceof \stdClass ? $spec : Json::tree($spec);
        $c = $config === null ? new \stdClass() : ($config instanceof \stdClass ? $config : Json::tree($config));
        if (!$s instanceof \stdClass) {
            throw new \InvalidArgumentException('spec must be an OpenAPI document (an object)');
        }

        return Merge::mergeSpec($s, $c instanceof \stdClass ? $c : new \stdClass());
    }

    /**
     * Routes → an OpenAPI 3 document (see SpecBuilder).
     *
     * @param iterable<array<string, mixed>> $routes
     */
    public static function buildSpec(iterable $routes, array $options = []): \stdClass
    {
        return SpecBuilder::build($routes, $options);
    }

    /** The document as served, as a PHP array. */
    public function document(): array
    {
        return json_decode($this->doc()['raw'], true, 512, JSON_THROW_ON_ERROR);
    }

    // ---- sources ---------------------------------------------------------------

    /** @return \Closure(): array{0: \stdClass, 1: string} */
    private function specSource(): \Closure
    {
        $o = $this->options;
        if (isset($o['spec'])) {
            return self::userSpec($o['spec']);
        }
        if (isset($o['spec_file']) && is_string($o['spec_file'])) {
            return self::fileSpec($o['spec_file']);
        }
        if (!empty($o['scan']) && class_exists('OpenApi\Generator')) {
            $dirs = (array) $o['scan'];

            return self::userSpec(static function () use ($dirs) {
                $gen = new \OpenApi\Generator();

                return $gen->generate($dirs);
            });
        }
        $base = rtrim((string) ($o['base_path'] ?? getcwd()), '/\\');
        $routes = $o['routes'] ?? null;
        $fallback = null;
        foreach (['openapi.json', 'public/openapi.json', 'docs/swagger.json', 'swagger.json'] as $f) {
            if (is_file("{$base}/{$f}")) {
                $fallback = self::fileSpec("{$base}/{$f}");
                break;
            }
        }
        $last = null;
        $lastKey = '';
        $readAt = 0.0;

        return function () use ($routes, $fallback, &$last, &$lastKey, &$readAt): array {
            // Routes are added at start-up: in a long-running server read them at most once a second.
            $now = microtime(true);
            if ($last !== null && $now - $readAt < 1.0) {
                return [$last, $lastKey];
            }
            $readAt = $now;
            $list = [];
            $flags = self::flags($this->options);
            foreach (is_callable($routes) ? $routes() : ($routes ?? []) as $r) {
                $r = self::routeOf($r, $flags);
                if ($r !== null && !$this->isOwn($r['path'])) {
                    $list[] = $r;
                }
            }
            if (!$list && $fallback !== null) {
                return $fallback();
            }
            $key = md5(serialize(array_map(static fn ($r) => [$r['method'], $r['path'], $r['name'] ?? '', $r['auth'] ?? ''], $list)));
            if ($last === null || $key !== $lastKey) {
                $lastKey = $key;
                $last = SpecBuilder::build($list, $this->options);
            }

            return [$last, $lastKey];
        };
    }

    /**
     * The detection switches from the options: ['infer' => bool, 'detect' => true|false|list].
     * `detect_auth` / `detectAuth`, `infer_request` / `inferRequest`; `auth` for every route turns detection off.
     *
     * @param array<string, mixed> $o
     * @return array{infer: bool, detect: mixed}
     */
    public static function flags(array $o): array
    {
        $detect = $o['detect_auth'] ?? $o['detectAuth'] ?? true;
        if (is_string($detect) && !in_array(strtolower($detect), ['1', 'true', 'on', 'yes', '0', 'false', 'off', 'no', ''], true)) {
            $detect = [$detect];
        } elseif (is_string($detect)) {
            $detect = in_array(strtolower($detect), ['1', 'true', 'on', 'yes'], true);
        }
        if (isset($o['auth']) && is_string($o['auth']) && $o['auth'] !== '' && $o['auth'] !== 'none') {
            $detect = false;
        }
        $infer = $o['infer_request'] ?? $o['inferRequest'] ?? true;

        return ['infer' => !in_array($infer, [false, 0, '0', 'false', 'off', 'no'], true), 'detect' => $detect];
    }

    /** ['GET', '/x', 'name'] or ['method' => .., 'path' => .., 'handler' => callable] → a builder route. */
    private static function routeOf(mixed $r, array $flags = ['infer' => true, 'detect' => true]): ?array
    {
        if (!is_array($r)) {
            return null;
        }
        if (array_is_list($r)) {
            $third = $r[2] ?? null;
            $isHandler = $third !== null && (!is_string($third) || Docs\Handler::reflect($third) !== null);
            $r = ['method' => $r[0] ?? 'GET', 'path' => $r[1] ?? null, 'name' => $isHandler ? null : $third, 'handler' => $isHandler ? $third : null] + (is_array($r[3] ?? null) ? ['meta' => $r[3]] : []);
        }
        if (!is_string($r['path'] ?? null)) {
            return null;
        }
        // 'middleware' => [...]: what runs in front of the route (Slim, PSR-15, plain), for sign-in detection
        if (isset($r['middleware']) && empty($r['auth']) && Docs\Auth::enabled($flags['detect']) && !Docs\Auth::isSignInPath((string) $r['path'])) {
            foreach (is_array($r['middleware']) && !is_callable($r['middleware']) ? $r['middleware'] : [$r['middleware']] as $mw) {
                $a = Docs\Auth::ofMiddleware($mw, $flags['detect']);
                if ($a !== null) {
                    $r['auth'] = $a;
                    break;
                }
            }
        }
        unset($r['middleware']);
        if (isset($r['handler']) && $r['handler'] !== null) {
            $found = Docs\Handler::describe($r['handler'], strtolower((string) ($r['method'] ?? 'GET')), (string) $r['path'], null, $flags);
            $r = array_filter($r, static fn ($v) => $v !== null) + $found;
            if ($found['meta'] ?? null) {
                $r['meta'] = array_merge($found['meta'], $r['meta'] ?? []);
            }
        }
        $r['method'] = strtoupper((string) ($r['method'] ?? 'GET'));

        return $r;
    }

    private function isOwn(string $path): bool
    {
        if ($this->prefix === '') {
            return (bool) preg_match('~^/(docs|collection|openapi\.json|_swc)~', $path);
        }

        return $path === $this->prefix || str_starts_with($path, $this->prefix . '/');
    }

    /** @return \Closure(): array{0: \stdClass, 1: string} */
    private static function userSpec(mixed $spec): \Closure
    {
        $parse = static function (mixed $x): \stdClass {
            if (is_object($x) && !$x instanceof \stdClass && method_exists($x, 'toJson')) {
                $x = $x->toJson(); // swagger-php's OpenApi, nelmio's generator output
            }
            if (is_string($x)) {
                $x = Json::decode($x);
            }
            $x = $x instanceof \stdClass ? $x : Json::tree($x);
            if (!$x instanceof \stdClass) {
                throw new \InvalidArgumentException('swastik-codes: spec must be an OpenAPI document (an object)');
            }

            return $x;
        };
        if ($spec instanceof \Closure || (is_array($spec) && is_callable($spec) && array_is_list($spec))) {
            $last = null;
            $lastKey = '';

            return static function () use ($spec, $parse, &$last, &$lastKey): array {
                $v = $spec();
                $key = is_string($v) ? md5($v) : (is_object($v) && !$v instanceof \stdClass ? 'o' . spl_object_id($v) : md5(serialize($v)));
                if ($last === null || $key !== $lastKey) {
                    $last = $parse($v);
                    $lastKey = $key;
                }

                return [$last, $lastKey];
            };
        }
        $fixed = null;

        return static function () use ($spec, $parse, &$fixed): array {
            $fixed ??= $parse($spec);

            return [$fixed, 'fixed'];
        };
    }

    /** @return \Closure(): array{0: \stdClass, 1: string} */
    private static function fileSpec(string $file): \Closure
    {
        $last = null;
        $mtime = -1;
        $checked = 0.0;

        return static function () use ($file, &$last, &$mtime, &$checked): array {
            $now = microtime(true);
            if ($last !== null && $now - $checked < 1.0) {
                return [$last, (string) $mtime];
            }
            $checked = $now;
            clearstatcache(true, $file);
            $m = @filemtime($file);
            if ($m === false) {
                if ($last !== null) {
                    return [$last, (string) $mtime];
                }
                throw new \RuntimeException("swastik-codes: {$file} was not found");
            }
            if ($last === null || $m !== $mtime) {
                try {
                    $v = Json::decode((string) file_get_contents($file));
                    if (!$v instanceof \stdClass) {
                        throw new \UnexpectedValueException('not a JSON object');
                    }
                    $last = $v;
                    $mtime = $m;
                } catch (\Throwable $e) {
                    if ($last === null) {
                        throw new \RuntimeException("swastik-codes: {$file} is not a JSON OpenAPI document: {$e->getMessage()}");
                    }
                    self::warn("{$file}: {$e->getMessage()}. Keeping the last good document.");
                }
            }

            return [$last, (string) $mtime];
        };
    }

    /** @return \Closure(): array{0: \stdClass, 1: string} */
    private function configSource(mixed $config): \Closure
    {
        if ($config === false) {
            $none = [new \stdClass(), 'none'];

            return static fn () => $none;
        }
        if (is_array($config) || $config instanceof \stdClass || (is_string($config) && str_starts_with(ltrim($config), '{'))) {
            $v = is_string($config) ? Json::decode($config) : Json::tree($config);
            $fixed = [Merge::check($v instanceof \stdClass ? $v : new \stdClass(), 'swastik-codes config'), 'fixed'];

            return static fn () => $fixed;
        }
        $explicit = is_string($config) && $config !== '';
        $base = rtrim((string) ($this->options['base_path'] ?? getcwd()), '/\\');
        $file = $explicit ? $config : $base . '/' . self::CONFIG_FILE;
        if ($explicit && !preg_match('~^([a-zA-Z]:)?[/\\\\]~', $file)) {
            $file = $base . '/' . $file;
        }
        $value = new \stdClass();
        $mtime = -1;
        $checked = 0.0;

        return static function () use ($file, $explicit, &$value, &$mtime, &$checked): array {
            $now = microtime(true);
            if ($now - $checked > 1.0) {
                $checked = $now;
                clearstatcache(true, $file);
                $m = @filemtime($file);
                if ($m === false) {
                    if ($mtime !== 0 && $explicit) {
                        self::warn("{$file} not found: the pages use your OpenAPI document as it is");
                    }
                    $mtime = 0;
                    $value = new \stdClass();
                } elseif ($m !== $mtime) {
                    $mtime = $m;
                    try {
                        $value = Merge::check(Json::decode((string) file_get_contents($file)), $file);
                    } catch (\Throwable $e) {
                        self::warn("{$file}: {$e->getMessage()}. Keeping the last good configuration.");
                    }
                }
            }

            return [$value, (string) $mtime . ':' . spl_object_id($value)];
        };
    }

    // ---- the document ----------------------------------------------------------

    /** @return array{title: string, description: string, raw: string, etag: string, enc: array<string, string>} */
    private function doc(): array
    {
        [$spec, $specKey] = ($this->spec)();
        [$cfg, $cfgKey] = ($this->config)();
        $key = spl_object_id($spec) . '|' . $specKey . '|' . $cfgKey;
        if ($this->cache !== null && $this->cache['key'] === $key) {
            return $this->cache['doc'];
        }
        $merged = Merge::mergeSpec($spec, $cfg);
        $raw = Json::encode($merged);
        $info = Json::get($merged, 'info');
        $title = Json::get($info, 'title');
        $desc = Json::get($info, 'description');
        $doc = [
            'title' => Json::truthy($title) ? Json::str($title) : 'API',
            'description' => Json::truthy($desc) ? Json::str($desc) : '',
            'raw' => $raw,
            'etag' => '"' . substr(rtrim(strtr(base64_encode(sha1($raw, true)), '+/', '-_'), '='), 0, 22) . '"',
            'enc' => [],
        ];
        $this->cache = ['key' => $key, 'doc' => $doc];

        return $doc;
    }

    private function encoded(string $enc): ?string
    {
        $doc = $this->cache['doc'];
        if (strlen($doc['raw']) < 1024) {
            return null;
        }
        if (!isset($doc['enc'][$enc])) {
            $out = $enc === 'br' ? \brotli_compress($doc['raw'], 5) : gzencode($doc['raw'], 6);
            if (!is_string($out)) {
                return null;
            }
            $this->cache['doc']['enc'][$enc] = $out;
        }

        return $this->cache['doc']['enc'][$enc];
    }

    // ---- assets ------------------------------------------------------------------

    public static function assetDir(): string
    {
        return dirname(__DIR__) . '/assets';
    }

    /** @return array<string, string> */
    private static function manifest(): array
    {
        if (self::$manifest === null) {
            $raw = @file_get_contents(self::assetDir() . '/manifest.json');
            if ($raw === false) {
                throw new \RuntimeException('swastik-codes: the page files were not found in ' . self::assetDir() . '. Reinstall the swastik-codes/docs package.');
            }
            self::$manifest = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        }

        return self::$manifest;
    }

    /** @return array{raw: string, gz: ?string, br: ?string, type: string, immutable: bool}|null */
    private static function asset(string $name): ?array
    {
        if (isset(self::$assets[$name])) {
            return self::$assets[$name];
        }
        $m = self::manifest();
        if ($name !== $m['js'] && $name !== $m['css'] && $name !== $m['logo']) {
            return null;
        }
        $file = self::assetDir() . '/' . $name;
        $read = static fn (string $f) => is_file($f) ? (string) file_get_contents($f) : null;
        $raw = $read($file);
        if ($raw === null) {
            return null;
        }
        $ext = substr($name, (int) strrpos($name, '.') + 1);

        return self::$assets[$name] = ['raw' => $raw, 'gz' => $read("{$file}.gz"), 'br' => $read("{$file}.br"), 'type' => self::TYPES[$ext] ?? 'application/octet-stream', 'immutable' => $name !== $m['logo']];
    }

    // ---- HTTP --------------------------------------------------------------------

    private static function esc(string $s): string
    {
        return strtr($s, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "'" => '&#39;']);
    }

    private static function pickEncoding(?string $header): ?string
    {
        $h = (string) $header;
        if (preg_match('/\bbr\b/', $h)) {
            return 'br';
        }

        return preg_match('/\bgzip\b/', $h) ? 'gzip' : null;
    }

    private function page(string $view, array $doc): string
    {
        $m = self::manifest();
        $boot = '{"view":"' . $view . '","spec":"openapi.json","docs":"docs","collection":"collection"}';
        $title = $doc['title'] . ' · ' . ($view === 'docs' ? 'Documentation' : 'Collection');
        $desc = trim(preg_replace('/\s+/u', ' ', preg_replace('/[#*_`>\[\]()]/', '', $doc['description']) ?? '') ?? '');
        if (preg_match_all('/./us', $desc, $chars) && count($chars[0]) > 155) {
            $desc = implode('', array_slice($chars[0], 0, 155));
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark">'
            . '<title>' . self::esc($title) . '</title>' . ($desc !== '' ? '<meta name="description" content="' . self::esc($desc) . '">' : '')
            . '<meta name="generator" content="Swastik Codes">'
            . '<link rel="icon" href="_swc/' . $m['logo'] . '" type="image/svg+xml"><link rel="stylesheet" href="_swc/' . $m['css'] . '">'
            . '<link rel="preload" href="openapi.json" as="fetch" crossorigin="anonymous">'
            . '</head><body><div id="swc-root"></div><script id="swc-boot" type="application/json">' . $boot . '</script>'
            . '<script src="_swc/' . $m['js'] . '"></script></body></html>';
    }

    /** Does this path belong to the pages? */
    public function matches(string $path): bool
    {
        if ($path !== $this->prefix && !str_starts_with($path, $this->prefix . '/')) {
            return false;
        }

        return $this->prefix !== '' || (bool) preg_match('~^/(docs|collection|openapi\.json|_swc/[^/]+)/?$~', $path);
    }

    /**
     * Answers one request, or returns null when it is not for the pages.
     *
     * @param array<string, string|list<string>> $headers request headers (any case)
     * @param string|null $url the path the browser asked for (default: $path), for redirects
     */
    public function handle(string $method, string $path, array $headers = [], ?string $url = null): ?Response
    {
        $method = strtoupper($method);
        $p = $path === '' ? '/' : $path;
        if (!$this->matches($p)) {
            return null;
        }
        $rest = substr($p, strlen($this->prefix));
        $rest = $rest === '' || $rest === false ? '/' : $rest;
        $lower = array_change_key_case($headers, CASE_LOWER);
        $header = static function (string $name) use ($lower): ?string {
            $v = $lower[$name] ?? null;

            return is_array($v) ? implode(',', $v) : $v;
        };
        $full = explode('?', $url ?? $p)[0];

        if ($method === 'OPTIONS' && $rest === '/openapi.json') {
            return new Response(204, self::cors($header('origin'), true), null);
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        $head = $method === 'HEAD';

        if ($rest === '/') {
            $parts = explode('/', $full);
            $to = str_ends_with($full, '/') ? 'docs' : end($parts) . '/docs';

            return new Response(302, ['location' => $to, 'cache-control' => 'no-cache'], null);
        }
        if (($rest === '/docs/' || $rest === '/collection/') && str_ends_with($full, '/')) {
            return new Response(301, ['location' => '../' . substr($rest, 1, -1)], null);
        }
        if ($rest === '/docs' || $rest === '/collection') {
            $doc = $this->doc();
            $h = [
                'content-type' => 'text/html; charset=utf-8',
                'cache-control' => 'no-cache',
                'x-content-type-options' => 'nosniff',
                'referrer-policy' => 'strict-origin-when-cross-origin',
            ];
            if ($this->csp) {
                $h['content-security-policy'] = self::CSP;
            }
            $body = $this->page(substr($rest, 1), $doc);
            $h['content-length'] = (string) strlen($body);

            return new Response(200, $h, $head ? null : $body);
        }
        if ($rest === '/openapi.json') {
            $doc = $this->doc();
            $h = ['content-type' => 'application/json; charset=utf-8', 'cache-control' => 'no-cache', 'etag' => $doc['etag'], 'vary' => 'Accept-Encoding, Origin', 'x-content-type-options' => 'nosniff'] + self::cors($header('origin'), false);
            if ($header('if-none-match') === $doc['etag']) {
                return new Response(304, $h, null);
            }
            $enc = self::pickEncoding($header('accept-encoding'));
            if ($enc === 'br' && !function_exists('brotli_compress')) {
                $enc = preg_match('/\bgzip\b/', (string) $header('accept-encoding')) ? 'gzip' : null;
            }
            $body = $enc !== null ? $this->encoded($enc) : null;
            if ($body !== null) {
                $h['content-encoding'] = $enc;
            }
            $body ??= $doc['raw'];
            $h['content-length'] = (string) strlen($body);

            return new Response(200, $h, $head ? null : $body);
        }
        if (str_starts_with($rest, '/_swc/')) {
            $a = self::asset(substr($rest, 6));
            if ($a === null) {
                return new Response(404, ['content-type' => 'text/plain'], 'Not found');
            }
            $enc = self::pickEncoding($header('accept-encoding'));
            $used = null;
            if ($enc === 'br' && $a['br'] !== null) {
                $used = 'br';
            } elseif (($enc === 'gzip' || ($enc === 'br' && preg_match('/\bgzip\b/', (string) $header('accept-encoding')))) && $a['gz'] !== null) {
                $used = 'gzip';
            }
            $body = $used === 'br' ? $a['br'] : ($used === 'gzip' ? $a['gz'] : $a['raw']);
            $h = [
                'content-type' => $a['type'],
                'cache-control' => $a['immutable'] ? 'public, max-age=31536000, immutable' : 'public, max-age=86400',
                'vary' => 'Accept-Encoding',
                'x-content-type-options' => 'nosniff',
                'content-length' => (string) strlen($body),
            ];
            if ($used !== null) {
                $h['content-encoding'] = $used;
            }

            return new Response(200, $h, $head ? null : $body);
        }

        return null;
    }

    /** Swastik Codes (web and desktop) may read openapi.json for "Run in Swastik Codes". */
    private static function cors(?string $origin, bool $preflight): array
    {
        if ($origin === null || !in_array($origin, self::ALLOWED_ORIGINS, true)) {
            return [];
        }
        $h = ['access-control-allow-origin' => $origin];
        if ($preflight) {
            $h['access-control-allow-methods'] = 'GET, HEAD';
            $h['access-control-allow-private-network'] = 'true';
            $h['access-control-max-age'] = '86400';
        }

        return $h;
    }
}
