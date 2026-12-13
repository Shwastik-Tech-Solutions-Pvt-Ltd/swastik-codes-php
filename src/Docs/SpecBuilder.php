<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * Routes → an OpenAPI 3 document, built the way the npm package's buildSpec
 * builds it: a summary from the handler's name (or the path), the first path
 * segment as the tag, {param} paths with their parameters, the request a route
 * takes (validation rules, typed parameters), and what #[Doc] or the
 * `operations` option add.
 *
 * A route is an array:
 *   method   'GET'
 *   path     '/products/{id}' (also /products/:id, /files/*, Slim's {id:\d+} and [/{x}])
 *   name     the handler's name ('listProducts'), for the summary
 *   meta     what #[Doc] says (see Attribute\Doc)
 *   request  found by the framework reader: ['path' => [name => info], 'query' => ..., 'header' => ...,
 *            'body' => schema, 'bodyType' => ..., 'multipart' => bool]; info = ['schema', 'required', 'description', 'example']
 *   response a schema found for the 200 response (a typed return value)
 *   auth     'bearer' | 'basic' | 'apiKey:header:X-Key', found in front of the route; 'none': public
 *   statuses the statuses the handler's code answers (201, 404, 422 ...)
 */
final class SpecBuilder
{
    private const PARAM_KEYS = ['type', 'required', 'description', 'example', 'enum', 'default'];
    private const BODY_METHODS = ['post', 'put', 'patch'];
    private const GENERIC_NAMES = ['', 'closure', '{closure}', 'anonymous', 'handler', 'handle', 'callback', 'cb', 'fn', 'middleware', 'router', '__invoke', 'invoke', 'process', 'action'];
    public const EMPTY_HINT = 'No routes were found yet. Install the package in a Laravel or Symfony app, mount it on Slim with `SwastikCodes\Docs\Slim\SwastikCodes::mount($app)`, list your routes in the `routes` option, or pass your own OpenAPI document as `spec`.';

    /** A JSON Schema that fits an example value (tree form). */
    public static function schemaOf(mixed $v, int $depth = 0): \stdClass
    {
        if ($v === null) {
            return new \stdClass();
        }
        if (is_array($v)) {
            return (object) ['type' => 'array', 'items' => $v && $depth < 12 ? self::schemaOf($v[0], $depth + 1) : new \stdClass()];
        }
        if (is_string($v)) {
            return (object) ['type' => 'string'];
        }
        if (is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v)) {
            return (object) ['type' => 'integer'];
        }
        if (is_float($v)) {
            return (object) ['type' => 'number'];
        }
        if (is_bool($v)) {
            return (object) ['type' => 'boolean'];
        }
        if (!$v instanceof \stdClass || $depth >= 12) {
            return new \stdClass();
        }
        $properties = new \stdClass();
        foreach (get_object_vars($v) as $k => $x) {
            $properties->{$k} = self::schemaOf($x, $depth + 1);
        }

        return (object) ['type' => 'object', 'properties' => $properties];
    }

    private static function paramOf(string $name, string $where, mixed $v): \stdClass
    {
        $v = Json::tree($v);
        $isSpec = $v instanceof \stdClass && !array_diff(array_map('strval', array_keys(get_object_vars($v))), self::PARAM_KEYS);
        $s = $isSpec ? $v : (object) ['example' => $v];
        $example = Json::get($s, 'example');
        $schema = is_string(Json::get($s, 'type')) ? (object) ['type' => $s->type] : ($example !== null ? self::schemaOf($example) : (object) ['type' => 'string']);
        if (is_array(Json::get($s, 'enum'))) {
            $schema->enum = $s->enum;
        }
        if (property_exists($s, 'default')) {
            $schema->default = $s->default;
        }
        $out = (object) ['name' => $name, 'in' => $where, 'required' => $where === 'path' ? true : Json::truthy(Json::get($s, 'required')), 'schema' => $schema];
        if (is_string(Json::get($s, 'description'))) {
            $out->description = $s->description;
        }
        if ($example !== null) {
            $out->example = $example;
        }

        return $out;
    }

    /** "/users/:id", "/users/{id:[0-9]+}", "/users/{id?}", "/users[/{id}]", "/files/*" → "/users/{id}". Null when it cannot. */
    public static function openApiPath(mixed $p): ?string
    {
        if (!is_string($p)) {
            return null;
        }
        $p = str_replace(['[', ']'], '', $p); // Slim/FastRoute optional segments
        $p = preg_replace('/\{(\w+)(?:[:<?][^{}]*(?:\{[^{}]*\}[^{}]*)*)?\}/', "\x01$1\x02", $p) ?? $p;
        $p = preg_replace('/:(\w+)(\{[^}]*\}|\([^)]*\))?[?*+]?/', "\x01$1\x02", $p) ?? $p;
        $p = str_replace(['{', '}'], '', $p);
        $p = preg_replace('/\*(\w+)/', "\x01$1\x02", $p) ?? $p;
        $p = str_replace('*', "\x01path\x02", $p);
        $p = strtr($p, ["\x01" => '{', "\x02" => '}']);
        $p = preg_replace('~/{2,}~', '/', $p) ?? $p;
        if (strlen($p) > 1) {
            $p = rtrim($p, '/');
            $p = $p === '' ? '/' : $p;
        }
        if (!str_starts_with($p, '/')) {
            $p = '/' . $p;
        }

        return preg_match('/[()\\\\\[\]|^$]/', $p) ? null : $p;
    }

    public static function titleCase(string $s): string
    {
        $t = preg_replace('/([a-z0-9])([A-Z])/', '$1 $2', $s) ?? $s;
        $t = strtolower(trim(preg_replace('/[-_.]+/', ' ', $t) ?? $t));

        return $t === '' ? '' : ucfirst($t);
    }

    public static function defaultSummary(string $path, ?string $name): string
    {
        $name ??= '';
        if (!in_array(strtolower($name), self::GENERIC_NAMES, true)) {
            return self::titleCase(preg_replace('/^\w+Controller[.#\s:@]*(?=\w)/', '', $name) ?? $name);
        }
        $parts = array_values(array_filter(explode('/', $path), static fn ($x) => $x !== ''));
        $last = end($parts);
        if ($last === false) {
            return 'Root';
        }
        if (str_starts_with($last, '{')) {
            $prev = $parts[count($parts) - 2] ?? null;
            $inner = substr($last, 1, -1);

            return $prev !== null && !str_starts_with($prev, '{') ? self::titleCase($prev) . ' by ' . strtolower(self::titleCase($inner)) : self::titleCase($inner);
        }

        return self::titleCase($last);
    }

    public static function defaultTag(string $path): string
    {
        foreach (explode('/', $path) as $part) {
            if ($part === '' || str_starts_with($part, '{') || $part === 'api' || preg_match('/^v\d+$/i', $part)) {
                continue;
            }

            return self::titleCase($part);
        }

        return '';
    }

    /**
     * Laravel/Symfony action names that say nothing on their own (index, show, store, ...)
     * → "listProducts", "getProduct", ...; any other name is returned as it is.
     */
    public static function actionName(string $method, string $path): string
    {
        $verbs = ['index' => 'list', 'list' => 'list', 'show' => 'get', 'store' => 'create', 'create' => 'create', 'update' => 'update', 'destroy' => 'delete', 'delete' => 'delete'];
        if (!isset($verbs[$method])) {
            return $method;
        }
        $parts = array_values(array_filter(explode('/', (string) self::openApiPath($path)), static fn ($x) => $x !== '' && !str_starts_with($x, '{')));
        $noun = end($parts);
        if ($noun === false || $noun === 'api' || preg_match('/^v\d+$/i', $noun)) {
            return $method;
        }
        $noun = str_replace(['-', '_'], ' ', $noun);
        if ($verbs[$method] !== 'list') {
            $noun = preg_match('/ies$/', $noun) ? substr($noun, 0, -3) . 'y' : (preg_match('/(ss|us|is)$/', $noun) ? $noun : (preg_match('/(ches|shes|xes|sses)$/', $noun) ? substr($noun, 0, -2) : rtrim($noun, 's')));
        }

        return $verbs[$method] . ' ' . $noun;
    }

    /** @param array<string, \stdClass> $schemes */
    private static function securityOf(mixed $auth, array &$schemes): ?array
    {
        if ($auth === false || $auth === 'none') {
            return [];
        }
        if (!Json::truthy($auth) || !is_string($auth)) {
            return null;
        }
        if ($auth === 'bearer') {
            $key = 'bearerAuth';
            $schemes[$key] = (object) ['type' => 'http', 'scheme' => 'bearer'];
        } elseif ($auth === 'basic') {
            $key = 'basicAuth';
            $schemes[$key] = (object) ['type' => 'http', 'scheme' => 'basic'];
        } else {
            if (!preg_match('/^apiKey(?::(header|query|cookie))?:(.+)$/i', $auth, $m)) {
                return null;
            }
            $key = 'apiKey_' . preg_replace('/\W+/', '_', $m[2]);
            $schemes[$key] = (object) ['type' => 'apiKey', 'in' => strtolower($m[1] !== '' ? $m[1] : 'header'), 'name' => $m[2]];
        }

        return [(object) [$key => []]];
    }

    /** title/version/description from composer.json in $dir. */
    public static function appInfo(?string $dir = null): \stdClass
    {
        $pkg = [];
        $file = rtrim($dir ?? (string) getcwd(), '/\\') . '/composer.json';
        if (is_file($file)) {
            $pkg = json_decode((string) @file_get_contents($file), true) ?: [];
        }
        $name = is_string($pkg['name'] ?? null) && $pkg['name'] !== '' ? $pkg['name'] : '';
        $info = (object) [
            'title' => $name !== '' ? substr($name, (int) strrpos('/' . $name, '/')) : 'API',
            'version' => is_string($pkg['version'] ?? null) ? $pkg['version'] : '1.0.0',
        ];
        if (is_string($pkg['description'] ?? null) && $pkg['description'] !== '') {
            $info->description = $pkg['description'];
        }

        return $info;
    }

    /** A body or response value: a class name, [Class::class], 'Class[]', or an example. */
    private static function content(mixed $v, TypeSchema $types): \stdClass
    {
        $cls = static fn ($x) => is_string($x) && (class_exists($x) || enum_exists($x));
        if ($cls($v)) {
            return (object) ['schema' => $types->ofName($v)];
        }
        if (is_string($v) && str_ends_with($v, '[]') && $cls(substr($v, 0, -2))) {
            return (object) ['schema' => (object) ['type' => 'array', 'items' => $types->ofName(substr($v, 0, -2))]];
        }
        if (is_array($v) && count($v) === 1 && array_is_list($v) && $cls($v[0])) {
            return (object) ['schema' => (object) ['type' => 'array', 'items' => $types->ofName($v[0])]];
        }
        $ex = Json::tree($v);

        return (object) ['schema' => self::schemaOf($ex), 'example' => $ex];
    }

    private static function responseOf(mixed $v, TypeSchema $types): \stdClass
    {
        $isSpec = is_array($v) && $v && !array_is_list($v) && !array_diff(array_keys($v), ['description', 'body']);
        $body = $isSpec ? ($v['body'] ?? null) : $v;
        $out = (object) ['description' => $isSpec && is_string($v['description'] ?? null) ? $v['description'] : 'Response'];
        if ($body !== null) {
            $out->content = (object) ['application/json' => self::content($body, $types)];
        }

        return $out;
    }

    private const STATUS_TEXT = [
        200 => 'Successful response', 201 => 'Created', 202 => 'Accepted', 204 => 'No content', 301 => 'Moved permanently', 302 => 'Found',
        304 => 'Not modified', 400 => 'Bad request', 401 => 'Unauthorized', 402 => 'Payment required', 403 => 'Forbidden', 404 => 'Not found',
        405 => 'Method not allowed', 409 => 'Conflict', 410 => 'Gone', 413 => 'Payload too large', 415 => 'Unsupported media type',
        422 => 'Validation failed', 429 => 'Too many requests', 500 => 'Server error', 501 => 'Not implemented', 502 => 'Bad gateway', 503 => 'Service unavailable',
    ];

    /**
     * The responses of a route nothing describes: the 2xx statuses its code answers
     * (200 when none), the typed return value on the first, and the error statuses.
     *
     * @param list<int> $statuses
     */
    private static function defaultResponses(mixed $schema, array $statuses): \stdClass
    {
        $statuses = array_values(array_unique(array_filter(array_map('intval', $statuses), static fn ($c) => $c >= 100 && $c <= 599)));
        $ok = array_values(array_filter($statuses, static fn ($c) => $c >= 200 && $c < 300));
        if (!$ok) {
            $ok = [200];
        }
        sort($ok);
        $out = new \stdClass();
        $placed = false;
        foreach ($ok as $c) {
            $x = (object) ['description' => self::STATUS_TEXT[$c] ?? ($c === 200 ? 'Successful response' : 'Response')];
            if (!$placed && $c !== 204 && $schema instanceof \stdClass) {
                $x->content = (object) ['application/json' => (object) ['schema' => $schema]];
                $placed = true;
            }
            $out->{(string) $c} = $x;
        }
        $errors = array_filter($statuses, static fn ($c) => $c >= 300);
        sort($errors);
        foreach ($errors as $c) {
            $out->{(string) $c} = (object) ['description' => self::STATUS_TEXT[$c] ?? 'Response'];
        }

        return $out;
    }

    /**
     * @param iterable<array<string, mixed>> $routes
     * @param array<string, mixed> $options auth, title, version, description, info, base_path, operations, hint
     */
    public static function build(iterable $routes, array $options = []): \stdClass
    {
        $schemes = [];
        $paths = new \stdClass();
        $tags = [];
        $types = new TypeSchema();
        $globalSecurity = self::securityOf($options['auth'] ?? null, $schemes);
        $operations = is_array($options['operations'] ?? null) ? $options['operations'] : [];
        foreach ($routes as $r) {
            $method = strtolower((string) ($r['method'] ?? 'GET'));
            $p = self::openApiPath($r['path'] ?? null);
            if ($p === null || !in_array($method, Merge::METHODS, true)) {
                continue;
            }
            $meta = is_array($r['meta'] ?? null) ? $r['meta'] : [];
            $extra = $operations[strtoupper($method) . ' ' . $p] ?? null;
            if (is_array($extra)) {
                $meta = array_merge($meta, $extra);
            }
            if (($meta['hidden'] ?? false) === true) {
                continue;
            }
            foreach (is_array($r['schemas'] ?? null) ? $r['schemas'] : [] as $name => $s) {
                $types->defs[(string) $name] ??= $s;
            }
            $item = $paths->{$p} ??= new \stdClass();
            if (isset($item->{$method})) {
                continue;
            }
            $op = isset($r['operation']) && $r['operation'] instanceof \stdClass ? clone $r['operation'] : new \stdClass();
            $op->summary = Json::truthy($meta['summary'] ?? null) ? $meta['summary'] : (Json::truthy($op->summary ?? null) ? $op->summary : self::defaultSummary($p, $r['name'] ?? null));
            if (is_string($meta['description'] ?? null)) {
                $op->description = $meta['description'];
            }
            $tag = ($meta['tag'] ?? null) ?: (is_array($meta['tags'] ?? null) ? ($meta['tags'][0] ?? null) : null) ?: (is_array($op->tags ?? null) ? ($op->tags[0] ?? null) : null) ?: self::defaultTag($p);
            if (Json::truthy($tag)) {
                $op->tags = [Json::str($tag)];
                if (!in_array($op->tags[0], $tags, true)) {
                    $tags[] = $op->tags[0];
                }
            }
            if (($meta['deprecated'] ?? null) === true) {
                $op->deprecated = true;
            }
            $params = is_array($op->parameters ?? null) ? $op->parameters : [];
            $has = static function (string $where, string $name) use (&$params): bool {
                foreach ($params as $x) {
                    if (Json::get($x, 'in') === $where && Json::get($x, 'name') === $name) {
                        return true;
                    }
                }

                return false;
            };
            $pathParams = is_array($meta['params'] ?? null) ? $meta['params'] : [];
            $found = is_array($r['request'] ?? null) ? $r['request'] : [];
            $foundParam = static function (string $name, string $where, array $f): \stdClass {
                $schema = ($f['schema'] ?? null) instanceof \stdClass && get_object_vars($f['schema']) ? $f['schema'] : (object) ['type' => 'string'];
                $x = (object) ['name' => $name, 'in' => $where, 'required' => $where === 'path' || !empty($f['required']), 'schema' => $schema];
                if (!empty($f['description'])) {
                    $x->description = $f['description'];
                }
                if (array_key_exists('example', $f) && $f['example'] !== null) {
                    $x->example = $f['example'];
                }

                return $x;
            };
            preg_match_all('/\{(\w+)\}/', $p, $mm);
            foreach ($mm[1] as $name) {
                if ($has('path', $name)) {
                    continue;
                }
                if (!array_key_exists($name, $pathParams) && isset($found['path'][$name])) {
                    $params[] = $foundParam($name, 'path', $found['path'][$name]);
                } else {
                    $params[] = self::paramOf($name, 'path', array_key_exists($name, $pathParams) ? $pathParams[$name] : new \stdClass());
                }
            }
            foreach (['query' => $meta['query'] ?? null, 'header' => $meta['headers'] ?? null] as $where => $src) {
                if (!is_array($src)) {
                    continue;
                }
                foreach ($src as $name => $v) {
                    if (!$has($where, (string) $name)) {
                        $params[] = self::paramOf((string) $name, $where, $v);
                    }
                }
            }
            foreach (['query', 'header'] as $where) {
                foreach (is_array($found[$where] ?? null) ? $found[$where] : [] as $name => $f) {
                    if (!$has($where, (string) $name)) {
                        $params[] = $foundParam((string) $name, $where, $f);
                    }
                }
            }
            if ($params) {
                $op->parameters = $params;
            }
            if (array_key_exists('body', $meta) && $meta['body'] !== null) {
                $type = is_string($meta['bodyType'] ?? null) ? $meta['bodyType'] : 'application/json';
                $op->requestBody = (object) ['required' => true, 'content' => (object) [$type => self::content($meta['body'], $types)]];
            } elseif (!isset($op->requestBody) && ($found['body'] ?? null) instanceof \stdClass) {
                $type = is_string($meta['bodyType'] ?? null) ? $meta['bodyType'] : ($found['bodyType'] ?? (!empty($found['multipart']) ? 'multipart/form-data' : 'application/json'));
                $req = Json::get($found['body'], 'required');
                $op->requestBody = (object) ['required' => (is_array($req) && count($req) > 0) || isset($found['body']->{'$ref'}), 'content' => (object) [$type => (object) ['schema' => $found['body']]]];
            } elseif (!isset($op->requestBody) && in_array($method, self::BODY_METHODS, true)) {
                $op->requestBody = (object) ['content' => (object) ['application/json' => (object) ['schema' => (object) ['type' => 'object']]]];
            }
            if (is_array($meta['responses'] ?? null)) {
                $op->responses = new \stdClass();
                foreach ($meta['responses'] as $code => $v) {
                    $op->responses->{(string) $code} = self::responseOf($v, $types);
                }
            } elseif (!isset($op->responses) || !get_object_vars($op->responses)) {
                $op->responses = self::defaultResponses($r['response'] ?? null, is_array($r['statuses'] ?? null) ? $r['statuses'] : []);
            }
            if (array_key_exists('auth', $meta)) {
                $sec = self::securityOf($meta['auth'], $schemes);
                if ($sec !== null) {
                    $op->security = $sec;
                }
            } elseif (!empty($r['auth']) && $globalSecurity === null) {
                $sec = self::securityOf($r['auth'], $schemes);
                if ($sec !== null) {
                    $op->security = $sec;
                }
            }
            $item->{$method} = $op;
        }
        $info = self::appInfo($options['base_path'] ?? null);
        foreach (['title', 'version', 'description'] as $k) {
            if (is_string($options[$k] ?? null) && $options[$k] !== '') {
                $info->{$k} = $options[$k];
            }
        }
        foreach (is_array($options['info'] ?? null) ? $options['info'] : [] as $k => $v) {
            $info->{$k} = Json::tree($v);
        }
        foreach (get_object_vars($paths) as $k => $item) {
            if (!get_object_vars($item)) {
                unset($paths->{$k});
            }
        }
        $doc = (object) ['openapi' => '3.0.3', 'info' => $info, 'paths' => $paths, 'tags' => array_map(static fn ($n) => (object) ['name' => $n], $tags)];
        $components = new \stdClass();
        if ($schemes) {
            $components->securitySchemes = (object) $schemes;
        }
        if ($types->defs) {
            $components->schemas = (object) $types->defs;
        }
        if (get_object_vars($components)) {
            $doc->components = $components;
        }
        if ($globalSecurity) {
            $doc->security = $globalSecurity;
        }
        if (!get_object_vars($paths) && !Json::truthy($info->description ?? null)) {
            $info->description = $options['hint'] ?? self::EMPTY_HINT;
        }

        return $doc;
    }
}
