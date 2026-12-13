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
    public static function describe(mixed $handler, string $method, string $path, ?callable $rules = null): array
    {
        $ref = self::reflect($handler);
        if ($ref === null) {
            return [];
        }
        [$fn, $class] = $ref;
        $key = ($class?->getName() ?? '') . '::' . $fn->getName() . '#' . ($fn instanceof \ReflectionFunction && $fn->isClosure() ? spl_object_id($handler instanceof \Closure ? $handler : $fn) : '') . ' ' . $method . ' ' . $path;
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
        $takesBody = in_array($method, ['post', 'put', 'patch', 'delete'], true);
        $fnDoc = (string) $fn->getDocComment();
        foreach ($fn->getParameters() as $p) {
            $t = $p->getType();
            $tn = $t instanceof \ReflectionNamedType ? $t->getName() : null;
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
        if ($request) {
            $out['request'] = $request;
        }

        $ret = $fn->getReturnType();
        $retDoc = TypeSchema::returnType($fnDoc);
        $retName = $ret instanceof \ReflectionNamedType ? $ret->getName() : null;
        $docModel = $retDoc !== null && preg_match('/[A-Z]/', $retDoc) && !preg_match('/Response|Request|View|Redirect|static|self|mixed|void/i', $retDoc);
        if ($docModel) {
            $s = $types->ofDocType($retDoc, $context);
            if ($s !== null && get_object_vars($s)) {
                $out['response'] = $s;
            }
        } elseif ($retName !== null && !$ret->isBuiltin() && TypeSchema::isModel($retName)) {
            $out['response'] = $types->ofName($retName, $context);
        }
        if ($types->defs) {
            $out['schemas'] = $types->defs;
        }

        return self::$cache[$key] = $out;
    }
}
