<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

use SwastikCodes\Docs\Attribute\Doc;

/**
 * What a route's handler tells about the route, read with reflection: its name,
 * #[Doc], typed path parameters, the request body or query it takes (Laravel
 * FormRequest rules, Symfony #[MapRequestPayload] / #[MapQueryString] DTOs) and
 * the class it returns.
 *
 * @internal
 */
final class Handler
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /** The reflection of any PHP callable or controller reference, and the class it belongs to. */
    public static function reflect(mixed $handler): ?array
    {
        try {
            if ($handler instanceof \Closure) {
                $f = new \ReflectionFunction($handler);
                $scope = $f->getClosureScopeClass()?->getName();

                return [$f, null, $scope];
            }
            if (is_string($handler)) {
                if (preg_match('/^([\w\\\\]+)(?:::|@|:)(\w+)$/', $handler, $m)) {
                    $handler = [$m[1], $m[2]];
                } elseif (class_exists($handler) && method_exists($handler, '__invoke')) {
                    $handler = [$handler, '__invoke'];
                } elseif (function_exists($handler)) {
                    return [new \ReflectionFunction($handler), null, null];
                } else {
                    return null;
                }
            }
            if (is_object($handler) && method_exists($handler, '__invoke')) {
                $handler = [$handler, '__invoke'];
            }
            if (is_array($handler) && count($handler) === 2 && is_string($handler[1])) {
                $class = is_object($handler[0]) ? get_class($handler[0]) : (string) $handler[0];
                if (!method_exists($class, $handler[1])) {
                    return null;
                }
                $m = new \ReflectionMethod($class, $handler[1]);

                return [$m, new \ReflectionClass($class), $class];
            }
        } catch (\Throwable) {
        }

        return null;
    }

    /**
     * @return array{name?: string, meta?: array<string, mixed>, request?: array<string, mixed>, response?: \stdClass, schemas?: array<string, \stdClass>}
     */
    /**
     * @param array{infer?: bool, detect?: mixed} $opts infer: read the handler's code for the request
     *        fields, inline validation and statuses (default true); detect: the detect_auth option
     */
    public static function describe(mixed $handler, string $method, string $path, ?callable $rules = null, array $opts = []): array
    {
        $ref = self::reflect($handler);
        if ($ref === null) {
            return [];
        }
        [$fn, $class] = $ref;
        $infer = ($opts['infer'] ?? true) !== false;
        $detect = $opts['detect'] ?? true;
        $key = ($class?->getName() ?? '') . '::' . $fn->getName() . '#' . ($fn instanceof \ReflectionFunction && $fn->isClosure() ? spl_object_id($handler instanceof \Closure ? $handler : $fn) : '') . ' ' . $method . ' ' . $path . ' ' . ($infer ? 1 : 0) . md5(serialize($detect));
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $out = [];
        $name = $fn->getName();
        if ($fn instanceof \ReflectionFunction && $fn->isClosure()) {
            $name = '';
        } elseif ($name === '__invoke' && $class !== null) {
            $name = preg_replace('/(Controller|Action|Handler)$/', '', $class->getShortName()) ?: $class->getShortName();
        } else {
            $name = SpecBuilder::actionName($name, $path);
        }
        $out['name'] = $name;

        $meta = [];
        foreach ([$class, $fn] as $where) {
            foreach ($where?->getAttributes(Doc::class) ?? [] as $a) {
                try {
                    $meta = array_merge($meta, $a->newInstance()->toArray());
                } catch (\Throwable) {
                }
            }
        }
        if ($meta) {
            $out['meta'] = $meta;
        }
        if (!isset($meta['summary']) && ($doc = TypeSchema::summaryOf((string) $fn->getDocComment())) !== '') {
            $out['meta']['summary'] = $doc;
        }

        $types = new TypeSchema();
        $context = $class?->getName();
        preg_match_all('/\{(\w+)/', $path, $mm);
        $pathNames = $mm[1];
        $request = [];
        $statuses = [];
        $requestVars = [];
        $takesBody = in_array($method, ['post', 'put', 'patch', 'delete'], true);
        $fnDoc = (string) $fn->getDocComment();
        foreach ($fn->getParameters() as $p) {
            $t = $p->getType();
            $tn = $t instanceof \ReflectionNamedType ? $t->getName() : null;
            if ($tn !== null && self::isRequestClass($tn)) {
                $requestVars[$p->getName()] = $tn;
            }
            if ($tn !== null && !in_array($p->getName(), $pathNames, true) && preg_match('/(?:^|\\\\)UploadedFile(?:Interface)?$/', $tn)) {
                $request['body'] ??= (object) ['type' => 'object', 'properties' => new \stdClass()];
                $request['body']->properties->{$p->getName()} = (object) ['type' => 'string', 'format' => 'binary'];
                $request['multipart'] = true;
                continue;
            }
            $attrs = array_map(static fn ($a) => $a->getName(), $p->getAttributes());
            $short = array_map(static fn ($n) => substr($n, (int) strrpos('\\' . $n, '\\')), $attrs);
            if (in_array($p->getName(), $pathNames, true) && ($tn === null || ($t instanceof \ReflectionNamedType && $t->isBuiltin()) || enum_exists($tn))) {
                $s = $types->ofReflection($t, TypeSchema::paramType($fnDoc, $p->getName()), $context);
                $request['path'][$p->getName()] = ['schema' => $s, 'required' => true];
                continue;
            }
            if ($tn === null || ($t instanceof \ReflectionNamedType && $t->isBuiltin())) {
                if (in_array('MapQueryParameter', $short, true)) {
                    $request['query'][$p->getName()] = ['schema' => $types->ofReflection($t, null, $context), 'required' => !$p->isOptional() && !$p->allowsNull()];
                }
                continue;
            }
            if (is_a($tn, 'Illuminate\Foundation\Http\FormRequest', true) && $rules !== null) {
                $r = $rules($tn);
                if (is_array($r) && $r) {
                    $statuses[] = 422;
                    $found = Rules::toSchema($r);
                    if ($takesBody) {
                        $request['body'] = $found['schema'];
                        if ($found['multipart']) {
                            $request['multipart'] = true;
                        }
                    } else {
                        $req = $found['schema']->required ?? [];
                        foreach (get_object_vars($found['schema']->properties) as $k => $s) {
                            $request['query'][(string) $k] = ['schema' => $s, 'required' => in_array($k, $req, true)];
                        }
                    }
                }
                continue;
            }
            if (in_array('MapRequestPayload', $short, true) && class_exists($tn)) {
                $request['body'] = $types->ofName($tn, $context);
                $statuses[] = 422;
                continue;
            }
            if (in_array('MapQueryString', $short, true) && class_exists($tn)) {
                $obj = $types->objectSchema($tn);
                $req = $obj->required ?? [];
                foreach (get_object_vars($obj->properties ?? new \stdClass()) as $k => $s) {
                    $request['query'][(string) $k] = ['schema' => $s, 'required' => in_array($k, $req, true)];
                }
                continue;
            }
            if (in_array('MapUploadedFile', $short, true)) {
                $request['body'] ??= (object) ['type' => 'object', 'properties' => new \stdClass()];
                $request['body']->properties->{$p->getName()} = (object) ['type' => 'string', 'format' => 'binary'];
                $request['multipart'] = true;
            }
        }
        $src = $infer || Auth::enabled($detect) ? Source::of($fn) : '';
        if ($infer && $src !== '') {
            $request = self::inferRequest($request, $src, $requestVars, $method, $takesBody, $context, $statuses, $types);
            foreach (Infer::statuses($src) as $code) {
                $statuses[] = $code;
            }
        }
        if ($request) {
            $out['request'] = $request;
        }
        if ($statuses) {
            $out['statuses'] = array_values(array_unique($statuses));
        }
        if (Auth::enabled($detect) && $src !== '' && !Auth::isSignInPath($path)) {
            $a = Auth::ofSource($src, false);
            if ($a !== null) {
                $out['auth'] = $a;
            }
        }

        $ret = $fn->getReturnType();
        $retDoc = TypeSchema::returnType($fnDoc);
        $retName = $ret instanceof \ReflectionNamedType ? $ret->getName() : null;
        $docModel = $retDoc !== null && preg_match('/[A-Z]/', $retDoc) && !preg_match('/Response|Request|View|Redirect|static|self|mixed|void/i', $retDoc);
        $docClass = $docModel && preg_match('/^\\\\?[A-Za-z_][\\w\\\\]*$/', $retDoc) ? TypeSchema::resolveClass($retDoc, $context) : null;
        if ($docClass !== null && class_exists($docClass) && is_a($docClass, Laravel\Eloquent::RESOURCE, true)) {
            $out['response'] = Laravel\Eloquent::response($docClass, $types);
        } elseif ($docModel) {
            $s = $types->ofDocType($retDoc, $context);
            if ($s !== null && get_object_vars($s)) {
                $out['response'] = $s;
            }
        } elseif ($retName !== null && !$ret->isBuiltin() && Laravel\Eloquent::handles($retName)) {
            $out['response'] = Laravel\Eloquent::response($retName, $types);
        } elseif ($retName !== null && !$ret->isBuiltin() && TypeSchema::isModel($retName)) {
            $out['response'] = $types->ofName($retName, $context);
        }
        if (!isset($out['response']) && $infer && $src !== '') {
            $s = self::returnedEloquent($src, $context, $types);
            if ($s !== null) {
                $out['response'] = $s;
            }
        }
        if ($types->defs) {
            $out['schemas'] = $types->defs;
        }

        return self::$cache[$key] = $out;
    }
    private static function isRequestClass(string $class): bool
    {
        foreach (['Illuminate\Http\Request', 'Symfony\Component\HttpFoundation\Request', 'Psr\Http\Message\ServerRequestInterface', 'Psr\Http\Message\RequestInterface'] as $base) {
            if (is_a($class, $base, true) || $class === $base) {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds what the handler's code says to what the framework declared: inline
     * validation rules first, then the fields it reads. Declared fields always win.
     *
     * @param array<string, mixed> $request
     * @param array<string, string> $requestVars
     * @param list<int> $statuses
     * @return array<string, mixed>
     */
    private static function inferRequest(array $request, string $src, array $requestVars, string $method, bool $takesBody, ?string $context, array &$statuses, TypeSchema $types): array
    {
        $bodyMethod = in_array($method, ['post', 'put', 'patch'], true);
        $inline = Infer::inlineRules($src, $context);
        if ($inline) {
            $statuses[] = 422;
            $found = Rules::toSchema($inline);
            if ($takesBody && $method !== 'delete' || $bodyMethod) {
                if (!isset($request['body'])) {
                    $request['body'] = $found['schema'];
                    if ($found['multipart']) {
                        $request['multipart'] = true;
                    }
                }
            } else {
                $req = $found['schema']->required ?? [];
                foreach (get_object_vars($found['schema']->properties) as $k => $s) {
                    $request['query'][(string) $k] ??= ['schema' => $s, 'required' => in_array($k, $req, true)];
                }
            }
        }
        $read = Infer::request($src, $requestVars, $method);
        $enum = static function (\stdClass $s) use ($context, $types): \stdClass {
            if (isset($s->{'x-enum-class'})) {
                $cls = TypeSchema::resolveClass((string) $s->{'x-enum-class'}, $context);
                unset($s->{'x-enum-class'});
                if (enum_exists($cls)) {
                    foreach (get_object_vars($types->ofClass($cls)) as $k => $v) {
                        $s->{$k} = $v;
                    }
                }
            }

            return $s;
        };
        foreach (['query', 'header'] as $where) {
            foreach ($read[$where] ?? [] as $name => $info) {
                if (!isset($request[$where][$name]) && !isset($request['path'][$name])) {
                    $info['schema'] = $enum($info['schema']);
                    $request[$where][$name] = $info;
                }
            }
        }
        $open = !isset($request['body']) || (($request['body']->type ?? null) === 'object' && !isset($request['body']->{'$ref'}) && !isset($request['body']->allOf));
        $declared = isset($request['body']);
        if ($open && (!empty($read['body']) || !empty($read['files']))) {
            $request['body'] ??= (object) ['type' => 'object', 'properties' => new \stdClass()];
            $request['body']->properties ??= new \stdClass();
            foreach ($read['body'] ?? [] as $name => $info) {
                $top = explode('.', (string) $name)[0];
                if ($declared && isset($request['body']->properties->{$top})) {
                    continue;
                }
                Rules::setField($request['body'], (string) $name, $enum($info['schema']), !empty($info['required']));
                if (array_key_exists('example', $info) && $info['example'] !== null && !str_contains((string) $name, '.')) {
                    $request['body']->properties->{$name}->example = $info['example'];
                }
            }
            foreach ($read['files'] ?? [] as $name) {
                if (!isset($request['body']->properties->{$name})) {
                    $request['body']->properties->{$name} = (object) ['type' => 'string', 'format' => 'binary'];
                }
                $request['multipart'] = true;
            }
        } elseif (!empty($read['files'])) {
            $request['multipart'] = true;
        }

        return $request;
    }

    /** `return new ProductResource($p)`, `ProductResource::collection(...)`, `Product::findOrFail($id)` → the response schema. */
    private static function returnedEloquent(string $src, ?string $context, TypeSchema $types): ?\stdClass
    {
        if (!preg_match_all('/\breturn\s+(?:response\s*\(\s*\)\s*->\s*json\s*\(\s*)?(?:new\s+)?\\\\?([A-Z][\w\\\\]*)(?:::(\w+))?\s*\(/', $src, $mm, PREG_SET_ORDER)) {
            return null;
        }
        foreach ($mm as $m) {
            $cls = TypeSchema::resolveClass($m[1], $context);
            if (!class_exists($cls)) {
                continue;
            }
            $call = $m[2] ?? '';
            if (is_a($cls, Laravel\Eloquent::RESOURCE, true)) {
                if ($call === '' || $call === 'make' || $call === 'collection') {
                    return Laravel\Eloquent::response($cls, $types, $call === 'collection');
                }
                continue;
            }
            if (is_a($cls, Laravel\Eloquent::MODEL, true)) {
                if (in_array($call, ['find', 'findOrFail', 'firstOrFail', 'first', 'sole', 'create', 'firstOrCreate', 'updateOrCreate'], true)) {
                    return $types->ofName($cls);
                }
                if (in_array($call, ['all', 'get'], true)) {
                    return (object) ['type' => 'array', 'items' => $types->ofName($cls)];
                }
            }
        }

        return null;
    }
}
