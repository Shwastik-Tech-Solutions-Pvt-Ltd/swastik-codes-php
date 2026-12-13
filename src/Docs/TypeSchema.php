<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * PHP types → JSON Schema, read with reflection: a class's public (and promoted)
 * properties become an object schema in components.schemas, typed with their
 * declared types, `@var` docblocks (Product[], list<Product>, array<string, int>)
 * and Symfony Validator constraint attributes (NotBlank, Email, Length, Range,
 * Choice, ...). Enums become `enum`, DateTimeInterface a date-time string.
 *
 * @internal
 */
final class TypeSchema
{
    /** @var array<string, \stdClass> */
    public array $defs = [];
    /** @var array<string, string> short name → class */
    private array $names = [];

    private const NOT_MODELS = [
        'Psr\Http\Message\ResponseInterface', 'Psr\Http\Message\ServerRequestInterface', 'Symfony\Component\HttpFoundation\Response',
        'Symfony\Component\HttpFoundation\Request', 'Illuminate\Http\Request', 'Illuminate\Contracts\Support\Responsable',
        'Illuminate\Contracts\Support\Renderable', 'Illuminate\View\View', 'Illuminate\Http\RedirectResponse', 'Traversable', 'Closure', 'Generator',
    ];

    /** Is this class a data model (not a request, a response or a service)? */
    public static function isModel(string $class): bool
    {
        if (!class_exists($class) && !enum_exists($class)) {
            return false;
        }
        foreach (self::NOT_MODELS as $base) {
            if (is_a($class, $base, true)) {
                return false;
            }
        }
        if (is_a($class, 'Illuminate\Http\Resources\Json\JsonResource', true) || is_a($class, 'Illuminate\Database\Eloquent\Model', true)) {
            return false; // their fields are not declared as properties
        }

        return true;
    }

    public function ofReflection(?\ReflectionType $t, ?string $doc = null, ?string $context = null): \stdClass
    {
        if ($doc !== null && $doc !== '' && ($s = $this->ofDocType($doc, $context)) !== null) {
            return $s;
        }
        if ($t instanceof \ReflectionNamedType) {
            return $this->ofName($t->getName(), $context);
        }
        if ($t instanceof \ReflectionUnionType) {
            $types = array_values(array_filter($t->getTypes(), static fn ($x) => !($x instanceof \ReflectionNamedType && in_array($x->getName(), ['null', 'false'], true))));
            if (count($types) === 1) {
                return $this->ofReflection($types[0], null, $context);
            }
            $any = new \stdClass();
            $any->oneOf = array_map(fn ($x) => $this->ofReflection($x, null, $context), $types);

            return $any;
        }

        return new \stdClass();
    }

    /** "int", "string[]", "list<App\Dto\Product>", "?Product", "array<string, int>" → a schema; null when unknown. */
    public function ofDocType(string $type, ?string $context = null): ?\stdClass
    {
        $type = trim($type);
        $type = ltrim($type, '?');
        if (str_contains($type, '|')) {
            $parts = array_values(array_filter(array_map('trim', explode('|', $type)), static fn ($x) => !in_array(strtolower($x), ['null', 'false'], true)));
            if (count($parts) !== 1) {
                return null;
            }
            $type = $parts[0];
        }
        if (str_ends_with($type, '[]')) {
            $items = $this->ofDocType(substr($type, 0, -2), $context);

            return (object) ['type' => 'array', 'items' => $items ?? new \stdClass()];
        }
        if (preg_match('/^(?:list|array|iterable|non-empty-list|non-empty-array|Collection|\\\\?Illuminate\\\\Support\\\\Collection)<(.+)>$/', $type, $m)) {
            $args = self::splitGeneric($m[1]);
            if (count($args) === 2 && preg_match('/^(string|non-empty-string)$/', $args[0])) {
                return (object) ['type' => 'object', 'additionalProperties' => $this->ofDocType($args[1], $context) ?? new \stdClass()];
            }

            return (object) ['type' => 'array', 'items' => $this->ofDocType(end($args), $context) ?? new \stdClass()];
        }
        if (!preg_match('/^\\\\?[A-Za-z_][\w\\\\-]*$/', $type)) {
            return null;
        }
        $name = $this->resolve($type, $context);

        return $this->ofName($name, $context);
    }

    /** @return list<string> */
    private static function splitGeneric(string $s): array
    {
        $out = [];
        $depth = 0;
        $cur = '';
        foreach (str_split($s) as $c) {
            if ($c === '<') {
                ++$depth;
            } elseif ($c === '>') {
                --$depth;
            }
            if ($c === ',' && $depth === 0) {
                $out[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $c;
        }
        $out[] = trim($cur);

        return $out;
    }

    /** A short class name as written in $context's file (its namespace and `use` lines) → the full name. */
    public static function resolveClass(string $name, ?string $context): string
    {
        return (new self())->resolve($name, $context);
    }

    /** A class name in a docblock, resolved against the declaring class's namespace and `use` lines. */
    private function resolve(string $name, ?string $context): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $builtin = ['int', 'integer', 'float', 'double', 'string', 'bool', 'boolean', 'array', 'mixed', 'object', 'true', 'false', 'null', 'positive-int', 'negative-int', 'non-negative-int', 'non-empty-string', 'numeric-string', 'class-string', 'scalar', 'numeric'];
        if (in_array(strtolower($name), $builtin, true) || $context === null) {
            return $name;
        }
        $first = explode('\\', $name)[0];
        foreach (self::uses($context) as $alias => $full) {
            if (strcasecmp($alias, $first) === 0) {
                return $full . substr($name, strlen($first));
            }
        }
        $ns = ($p = strrpos($context, '\\')) !== false ? substr($context, 0, $p) : '';
        $candidate = $ns !== '' ? $ns . '\\' . $name : $name;

        return class_exists($candidate) || enum_exists($candidate) ? $candidate : $name;
    }

    /** @var array<string, array<string, string>> */
    private static array $useCache = [];

    /** @return array<string, string> alias → class, from the `use` lines of the file declaring $class. */
    private static function uses(string $class): array
    {
        if (isset(self::$useCache[$class])) {
            return self::$useCache[$class];
        }
        $out = [];
        try {
            $file = (new \ReflectionClass($class))->getFileName();
            $src = $file ? (string) @file_get_contents($file, false, null, 0, 200000) : '';
            if (preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?\s*;/m', $src, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) {
                    $alias = $m[2] ?? '';
                    $out[$alias !== '' ? $alias : substr($m[1], (int) strrpos('\\' . $m[1], '\\'))] = $m[1];
                }
            }
        } catch (\Throwable) {
        }

        return self::$useCache[$class] = $out;
    }

    public function ofName(string $name, ?string $context = null): \stdClass
    {
        switch (strtolower(ltrim($name, '\\'))) {
            case 'int': case 'integer': case 'positive-int': case 'negative-int': case 'non-negative-int':
                return (object) ['type' => 'integer'];
            case 'float': case 'double': case 'numeric':
                return (object) ['type' => 'number'];
            case 'string': case 'non-empty-string': case 'numeric-string': case 'class-string':
                return (object) ['type' => 'string'];
            case 'bool': case 'boolean': case 'true': case 'false':
                return (object) ['type' => 'boolean'];
            case 'array': case 'iterable':
                return (object) ['type' => 'array', 'items' => new \stdClass()];
            case 'self': case 'static':
                return $context !== null ? $this->ofClass($context) : new \stdClass();
        }
        $name = ltrim($name, '\\');
        if (is_a($name, \DateTimeInterface::class, true)) {
            return (object) ['type' => 'string', 'format' => 'date-time'];
        }
        if (enum_exists($name) || class_exists($name)) {
            return $this->ofClass($name);
        }

        return new \stdClass();
    }

    public function ofClass(string $class): \stdClass
    {
        if (enum_exists($class)) {
            $cases = $class::cases();
            if (is_subclass_of($class, \BackedEnum::class)) {
                $values = array_map(static fn ($c) => $c->value, $cases);

                return (object) ['type' => $values && is_int($values[0]) ? 'integer' : 'string', 'enum' => $values];
            }

            return (object) ['type' => 'string', 'enum' => array_map(static fn ($c) => $c->name, $cases)];
        }
        $eloquent = Laravel\Eloquent::handles($class);
        if (!$eloquent && !self::isModel($class)) {
            return new \stdClass();
        }
        $short = substr($class, (int) strrpos('\\' . $class, '\\'));
        $key = $short;
        if (isset($this->names[$key]) && $this->names[$key] !== $class) {
            $key = str_replace('\\', '.', $class);
        }
        if (!isset($this->defs[$key])) {
            $this->names[$key] = $class;
            $this->defs[$key] = new \stdClass(); // placeholder: recursive types
            $this->defs[$key] = $eloquent ? Laravel\Eloquent::schema($class, $this) : $this->objectSchema($class);
        }

        return (object) ['$ref' => '#/components/schemas/' . $key];
    }

    /** The class's public properties (promoted constructor parameters included) → an object schema. */
    public function objectSchema(string $class): \stdClass
    {
        $props = new \stdClass();
        $required = [];
        try {
            $rc = new \ReflectionClass($class);
        } catch (\ReflectionException) {
            return (object) ['type' => 'object'];
        }
        $ctorParams = [];
        foreach ($rc->getConstructor()?->getParameters() ?? [] as $p) {
            $ctorParams[$p->getName()] = $p;
        }
        foreach ($rc->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if ($prop->isStatic()) {
                continue;
            }
            $name = $prop->getName();
            $doc = self::varType((string) $prop->getDocComment());
            if ($doc === null && $prop->isPromoted() && ($ctor = $rc->getConstructor()) !== null) {
                $doc = self::paramType((string) $ctor->getDocComment(), $name);
            }
            $s = $this->ofReflection($prop->getType(), $doc, $prop->getDeclaringClass()->getName());
            $s = clone $s;
            $req = false;
            $param = $ctorParams[$name] ?? null;
            if ($param !== null) {
                $req = !$param->isOptional() && !$param->allowsNull();
                if ($param->isDefaultValueAvailable() && !isset($s->{'$ref'})) {
                    try {
                        $d = $param->getDefaultValue();
                        if ($d !== null && (is_scalar($d) || is_array($d) || $d instanceof \UnitEnum)) {
                            $s->default = Json::tree($d);
                        }
                    } catch (\Throwable) {
                    }
                }
            } elseif ($prop->hasType() && !$prop->getType()->allowsNull() && !$prop->hasDefaultValue()) {
                $req = true;
            }
            if ($desc = self::summaryOf((string) $prop->getDocComment())) {
                $s->description = $desc;
            }
            $req = $this->constraints($prop->getAttributes(), $s) ?? $req;
            if ($param !== null && $prop->isPromoted()) {
                $req = $this->constraints($param->getAttributes(), $s) ?? $req;
            }
            if (isset($s->{'$ref'}) && count(get_object_vars($s)) > 1) {
                // OpenAPI 3.0: siblings of $ref are ignored, so wrap it.
                $ref = $s->{'$ref'};
                unset($s->{'$ref'});
                $s->allOf = [(object) ['$ref' => $ref]];
            }
            $props->{$name} = $s;
            if ($req) {
                $required[] = $name;
            }
        }
        $out = (object) ['type' => 'object', 'properties' => $props];
        if ($required) {
            $out->required = $required;
        }

        return $out;
    }

    /**
     * Symfony Validator (and look-alike) constraint attributes, matched by short name.
     * Returns true/false when a constraint says whether the field is required, null otherwise.
     *
     * @param list<\ReflectionAttribute<object>> $attrs
     */
    public function constraints(array $attrs, \stdClass $s): ?bool
    {
        $req = null;
        foreach ($attrs as $a) {
            $short = substr($a->getName(), (int) strrpos('\\' . $a->getName(), '\\'));
            try {
                $args = $a->getArguments();
            } catch (\Throwable) {
                $args = [];
            }
            $arg = static fn (string $k, int $i = -1) => $args[$k] ?? ($i >= 0 ? ($args[$i] ?? null) : null);
            $isString = ($s->type ?? null) === 'string';
            $isArray = ($s->type ?? null) === 'array';
            switch ($short) {
                case 'NotBlank': case 'NotNull':
                    $req = true;
                    break;
                case 'Email':
                    $s->format = 'email';
                    break;
                case 'Url':
                    $s->format = 'uri';
                    break;
                case 'Uuid':
                    $s->format = 'uuid';
                    break;
                case 'Ip':
                    $s->format = 'ipv4';
                    break;
                case 'Date':
                    $s->format = 'date';
                    break;
                case 'DateTime':
                    $s->format = 'date-time';
                    break;
                case 'Positive':
                    $s->minimum = 1;
                    break;
                case 'PositiveOrZero':
                    $s->minimum = 0;
                    break;
                case 'Length': case 'Count': case 'Range':
                    $min = $arg('min');
                    $max = $arg('max');
                    if ($short === 'Length' || ($short !== 'Range' && $isString)) {
                        $kmin = 'minLength';
                        $kmax = 'maxLength';
                    } elseif ($short === 'Count' || $isArray) {
                        $kmin = 'minItems';
                        $kmax = 'maxItems';
                    } else {
                        $kmin = 'minimum';
                        $kmax = 'maximum';
                    }
                    if (is_int($min) || is_float($min)) {
                        $s->{$kmin} = $min;
                    }
                    if (is_int($max) || is_float($max)) {
                        $s->{$kmax} = $max;
                    }
                    break;
                case 'Choice':
                    $choices = $arg('choices', 0);
                    if (is_array($choices) && array_is_list($choices)) {
                        $s->enum = $choices;
                    }
                    break;
                case 'Regex':
                    $p = $arg('pattern', 0);
                    if (is_string($p)) {
                        $s->pattern = preg_replace('~^(.)(.*)\1[a-zA-Z]*$~s', '$2', $p);
                    }
                    break;
            }
        }

        return $req;
    }

    public static function varType(string $doc): ?string
    {
        return preg_match('/@var\s+([^\s*]+)/', $doc, $m) ? $m[1] : null;
    }

    public static function paramType(string $doc, string $name): ?string
    {
        return preg_match('/@param\s+([^\s*]+)\s+\$' . preg_quote($name, '/') . '\b/', $doc, $m) ? $m[1] : null;
    }

    public static function returnType(string $doc): ?string
    {
        return preg_match('/@return\s+([^\s*]+)/', $doc, $m) ? $m[1] : null;
    }

    /** The first line of a docblock that is not a tag. */
    public static function summaryOf(string $doc): string
    {
        foreach (preg_split('/\R/', $doc) ?: [] as $line) {
            $l = trim(preg_replace('~^\s*(/\*\*|\*/|\*)~', '', $line) ?? '');
            $l = trim(preg_replace('~\*/$~', '', $l) ?? '');
            if ($l !== '' && $l[0] !== '@') {
                return $l;
            }
        }

        return '';
    }
}
