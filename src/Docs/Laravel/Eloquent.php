<?php

declare(strict_types=1);

namespace SwastikCodes\Docs\Laravel;

use SwastikCodes\Docs\Infer;
use SwastikCodes\Docs\Source;
use SwastikCodes\Docs\TypeSchema;

/**
 * Eloquent models and API resources → schemas. A model's fields come from its
 * `@property` docblocks, `$casts` / `casts()`, `$fillable`, the key and the
 * timestamps, less `$hidden` (or only `$visible`). A JsonResource's fields come
 * from the array its toArray() returns (read from its source: `'id' => $this->id`,
 * `(int)` casts, nested resources), typed from its model (`@mixin Product`, or the
 * model of the same name), and wrapped in `data` unless `$wrap` is null.
 * Nothing touches the database: models are never instantiated through their
 * constructor.
 *
 * @internal
 */
final class Eloquent
{
    public const MODEL = 'Illuminate\Database\Eloquent\Model';
    public const RESOURCE = 'Illuminate\Http\Resources\Json\JsonResource';
    public const COLLECTION = 'Illuminate\Http\Resources\Json\ResourceCollection';

    public static function handles(string $class): bool
    {
        return class_exists($class) && (is_a($class, self::MODEL, true) || is_a($class, self::RESOURCE, true));
    }

    /** The schema for a component: a model's or a resource's own fields (no `data` wrapper). */
    public static function schema(string $class, TypeSchema $types): \stdClass
    {
        try {
            if (is_a($class, self::COLLECTION, true)) {
                $item = self::collects($class);

                return (object) ['type' => 'array', 'items' => $item !== null ? $types->ofName($item) : new \stdClass()];
            }
            if (is_a($class, self::RESOURCE, true)) {
                return self::resourceSchema($class, $types);
            }
            if (is_a($class, self::MODEL, true)) {
                return self::modelSchema($class, $types);
            }
        } catch (\Throwable) {
        }

        return (object) ['type' => 'object'];
    }

    /** What a route returning $class answers: resources wrapped in `data`. $list: Resource::collection(). */
    public static function response(string $class, TypeSchema $types, bool $list = false): \stdClass
    {
        $inner = $types->ofName($class);
        if ($list && !is_a($class, self::COLLECTION, true)) {
            $inner = (object) ['type' => 'array', 'items' => $inner];
        }
        if (!is_a($class, self::RESOURCE, true)) {
            return $inner;
        }
        $wrap = 'data';
        try {
            $rc = new \ReflectionClass($class);
            if ($rc->hasProperty('wrap')) {
                $w = $rc->getStaticPropertyValue('wrap', 'data');
                $wrap = is_string($w) && $w !== '' ? $w : null;
            }
        } catch (\Throwable) {
        }
        if ($wrap === null && !$list && !is_a($class, self::COLLECTION, true)) {
            return $inner;
        }

        return (object) ['type' => 'object', 'properties' => (object) [$wrap ?? 'data' => $inner]];
    }

    private static function collects(string $class): ?string
    {
        try {
            $d = (new \ReflectionClass($class))->getDefaultProperties()['collects'] ?? null;
            if (is_string($d) && class_exists($d)) {
                return $d;
            }
        } catch (\Throwable) {
        }
        $guess = preg_replace('/Collection$/', '', $class);
        foreach ([$guess . 'Resource', $guess] as $c) {
            if ($c !== $class && class_exists($c)) {
                return $c;
            }
        }

        return null;
    }

    public static function modelSchema(string $class, TypeSchema $types): \stdClass
    {
        $rc = new \ReflectionClass($class);
        $d = $rc->getDefaultProperties();
        $props = [];
        $key = is_string($d['primaryKey'] ?? null) ? $d['primaryKey'] : 'id';
        $props[$key] = (object) ['type' => ($d['keyType'] ?? 'int') === 'string' ? 'string' : 'integer'];
        foreach (is_array($d['fillable'] ?? null) ? $d['fillable'] : [] as $f) {
            if (is_string($f)) {
                $props[$f] ??= (object) ['type' => 'string'];
            }
        }
        $casts = is_array($d['casts'] ?? null) ? $d['casts'] : [];
        if ($rc->hasMethod('casts') && $rc->getMethod('casts')->getDeclaringClass()->getName() !== self::MODEL) {
            try {
                $m = $rc->getMethod('casts');
                $more = $m->invoke($rc->newInstanceWithoutConstructor());
                if (is_array($more)) {
                    $casts = array_merge($casts, $more);
                }
            } catch (\Throwable) {
            }
        }
        foreach ($casts as $f => $cast) {
            if (is_string($f) && is_string($cast)) {
                $props[$f] = self::castSchema($cast, $types);
            }
        }
        // @property int $id, @property-read \Carbon\Carbon $created_at (ide-helper style)
        for ($c = $rc; $c !== false && $c->getName() !== self::MODEL; $c = $c->getParentClass()) {
            if (preg_match_all('/@property(?:-read)?\s+([^\s*]+)\s+\$(\w+)/', (string) $c->getDocComment(), $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) {
                    if (isset($props[$m[2]]) && ($props[$m[2]]->type ?? 'string') !== 'string') {
                        continue;
                    }
                    $s = $types->ofDocType($m[1], $c->getName());
                    if ($s !== null && get_object_vars($s) && !self::isRelation($m[1])) {
                        $props[$m[2]] = $s;
                    }
                }
            }
        }
        if (($d['timestamps'] ?? true) === true) {
            foreach (['created_at', 'updated_at'] as $t) {
                $props[$t] ??= (object) ['type' => 'string', 'format' => 'date-time'];
            }
        }
        $hidden = is_array($d['hidden'] ?? null) ? $d['hidden'] : [];
        $visible = is_array($d['visible'] ?? null) ? $d['visible'] : [];
        foreach (array_keys($props) as $f) {
            if (in_array($f, $hidden, true) || ($visible && !in_array($f, $visible, true))) {
                unset($props[$f]);
            }
        }

        return (object) ['type' => 'object', 'properties' => (object) $props];
    }

    private static function isRelation(string $type): bool
    {
        return (bool) preg_match('/Collection|Relation|Builder/', $type);
    }

    private static function castSchema(string $cast, TypeSchema $types): \stdClass
    {
        $base = strtolower(explode(':', $cast, 2)[0]);
        switch ($base) {
            case 'int': case 'integer': case 'timestamp':
                return (object) ['type' => 'integer'];
            case 'real': case 'float': case 'double': case 'decimal':
                return (object) ['type' => 'number'];
            case 'bool': case 'boolean':
                return (object) ['type' => 'boolean'];
            case 'array': case 'json': case 'object': case 'collection': case 'encrypted:array': case 'encrypted:collection':
                return (object) ['type' => $base === 'array' || $base === 'collection' ? 'array' : 'object'];
            case 'date': case 'immutable_date':
                return (object) ['type' => 'string', 'format' => 'date'];
            case 'datetime': case 'immutable_datetime': case 'custom_datetime':
                return (object) ['type' => 'string', 'format' => 'date-time'];
            case 'hashed':
                return (object) ['type' => 'string', 'format' => 'password'];
        }
        if (enum_exists($cast)) {
            return $types->ofClass($cast);
        }
        if (str_contains($cast, 'AsArrayObject') || str_contains($cast, 'AsCollection')) {
            return (object) ['type' => 'object'];
        }

        return (object) ['type' => 'string'];
    }

    /** The model a resource wraps: `@mixin Product`, or Product next to the resource or in App\Models. */
    private static function modelOf(string $resource): ?string
    {
        try {
            $rc = new \ReflectionClass($resource);
            if (preg_match('/@mixin\s+([^\s*]+)/', (string) $rc->getDocComment(), $m)) {
                $c = TypeSchema::resolveClass($m[1], $resource);
                if (class_exists($c) && is_a($c, self::MODEL, true)) {
                    return $c;
                }
            }
            $short = preg_replace('/Resource$/', '', $rc->getShortName());
            if ($short === '' || $short === $rc->getShortName()) {
                return null;
            }
            foreach ([TypeSchema::resolveClass($short, $resource), 'App\Models\\' . $short, 'App\\' . $short] as $c) {
                if (class_exists($c) && is_a($c, self::MODEL, true)) {
                    return $c;
                }
            }
        } catch (\Throwable) {
        }

        return null;
    }

    public static function resourceSchema(string $class, TypeSchema $types): \stdClass
    {
        $model = self::modelOf($class);
        $modelProps = $model !== null ? (array) (self::modelSchema($model, $types)->properties ?? []) : [];
        $rc = new \ReflectionClass($class);
        $own = $rc->hasMethod('toArray') && $rc->getMethod('toArray')->getDeclaringClass()->getName() !== self::RESOURCE;
        $src = $own ? Source::of($rc->getMethod('toArray')) : '';
        if ($src === '' || !preg_match('/\breturn\s*(\[)/', $src, $m, PREG_OFFSET_CAPTURE)) {
            return (object) ['type' => 'object', 'properties' => (object) $modelProps];
        }
        $arr = Infer::arrayLiteral(substr($src, $m[1][1]));
        if (!is_array($arr)) {
            return (object) ['type' => 'object', 'properties' => (object) $modelProps];
        }

        return self::fromArray($arr, $modelProps, $types, $class);
    }

    /** @param array<int|string, mixed> $arr @param array<string, \stdClass> $modelProps */
    private static function fromArray(array $arr, array $modelProps, TypeSchema $types, string $context, int $depth = 0): \stdClass
    {
        $props = new \stdClass();
        foreach ($arr as $k => $v) {
            if (!is_string($k)) {
                // ...parent::toArray($request) or a spread: the model's fields
                if (is_array($v) && preg_match('/^\.\.\.\s*parent::toArray|^\.\.\.\s*\$this->resource->toArray/', (string) ($v['__expr'] ?? ''))) {
                    foreach ($modelProps as $mk => $ms) {
                        $props->{$mk} ??= $ms;
                    }
                }
                continue;
            }
            if (is_array($v) && !isset($v['__expr'])) {
                $props->{$k} = $depth < 4 ? self::fromArray($v, $modelProps, $types, $context, $depth + 1) : (object) ['type' => 'object'];
                continue;
            }
            if (!is_array($v)) {
                $props->{$k} = \SwastikCodes\Docs\SpecBuilder::schemaOf($v);
                continue;
            }
            $props->{$k} = self::exprSchema((string) $v['__expr'], $modelProps, $types, $context);
        }

        return (object) ['type' => 'object', 'properties' => $props];
    }

    /** @param array<string, \stdClass> $modelProps */
    private static function exprSchema(string $e, array $modelProps, TypeSchema $types, string $context): \stdClass
    {
        $e = trim($e);
        if (preg_match('/^\(\s*(int|integer|float|double|bool|boolean|string)\s*\)/', $e, $m)) {
            return (object) ['type' => match ($m[1]) { 'int', 'integer' => 'integer', 'float', 'double' => 'number', 'bool', 'boolean' => 'boolean', default => 'string' }];
        }
        if (preg_match('/^(?:new\s+)?\\\\?([\w\\\\]+?)(?:::(collection|make))?\s*\(/', $e, $m) && $m[1] !== 'parent') {
            $c = TypeSchema::resolveClass($m[1], $context);
            if (class_exists($c) && is_a($c, self::RESOURCE, true)) {
                $ref = $types->ofName($c);

                return ($m[2] ?? '') === 'collection' ? (object) ['type' => 'array', 'items' => $ref] : $ref;
            }
        }
        if (preg_match('/->\s*(?:toIso8601String|toIso8601ZuluString|toDateTimeString|toAtomString|toRfc3339String|toJSON)\s*\(/', $e)) {
            return (object) ['type' => 'string', 'format' => 'date-time'];
        }
        if (preg_match('/->\s*(?:toDateString|format)\s*\(/', $e)) {
            return (object) ['type' => 'string'];
        }
        if (preg_match('/^\$this\s*->\s*(?:resource\s*->\s*)?(\w+)\b(?!\s*\()/', $e, $m) && isset($modelProps[$m[1]])) {
            return clone $modelProps[$m[1]];
        }
        if (preg_match('/^\$this\s*->\s*(?:whenNotNull|when|mergeWhen)\s*\(/', $e)) {
            return new \stdClass();
        }

        return new \stdClass();
    }
}
