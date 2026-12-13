<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * Laravel validation rules → JSON Schema ('name' => 'required|string|max:255',
 * 'items.*.sku' => ['required', 'string'], Rule::in([...]), ...). Needs no Laravel.
 *
 * @internal
 */
final class Rules
{
    /**
     * @param array<string, mixed> $rules
     * @return array{schema: \stdClass, multipart: bool}
     */
    public static function toSchema(array $rules): array
    {
        $root = (object) ['type' => 'object', 'properties' => new \stdClass()];
        $multipart = false;
        // Parents first, so "items" => "array" is set before "items.*" fills it.
        uksort($rules, static fn ($a, $b) => substr_count((string) $a, '.') <=> substr_count((string) $b, '.'));
        foreach ($rules as $field => $rule) {
            [$leaf, $required, $file] = self::field(self::list($rule));
            $multipart = $multipart || $file;
            self::setField($root, (string) $field, $leaf, $required);
            if (in_array('confirmed', array_map(static fn ($x) => is_string($x) ? $x : '', self::list($rule)), true) && !str_contains((string) $field, '.')) {
                self::setField($root, $field . '_confirmation', clone $leaf, $required);
            }
        }

        return ['schema' => $root, 'multipart' => $multipart];
    }

    /** @return list<mixed> */
    private static function list(mixed $rule): array
    {
        if (is_string($rule)) {
            return explode('|', $rule);
        }
        if (is_array($rule)) {
            $out = [];
            foreach ($rule as $r) {
                // 'regex:/a|b/' must stay whole inside an array
                $out[] = $r;
            }

            return $out;
        }

        return [$rule];
    }

    /**
     * @param list<mixed> $rules
     * @return array{0: \stdClass, 1: bool, 2: bool}
     */
    private static function field(array $rules): array
    {
        $s = new \stdClass();
        $required = false;
        $file = false;
        $sizes = [];
        foreach ($rules as $r) {
            if (is_object($r)) {
                $cls = get_class($r);
                if (str_ends_with($cls, '\Enum')) {
                    try {
                        $p = new \ReflectionProperty($r, 'type');
                        $type = $p->getValue($r);
                        if (is_string($type) && enum_exists($type)) {
                            foreach (get_object_vars((new TypeSchema())->ofClass($type)) as $k => $v) {
                                $s->{$k} = $v;
                            }
                        }
                    } catch (\Throwable) {
                    }
                    continue;
                }
                if (str_ends_with($cls, '\File') || str_ends_with($cls, '\ImageFile')) {
                    $file = true;
                    $s->type = 'string';
                    $s->format = 'binary';
                    continue;
                }
                if (!method_exists($r, '__toString')) {
                    continue;
                }
                $r = (string) $r; // Rule::in(), Rule::requiredIf(), Password::min() ...
            }
            if (!is_string($r)) {
                continue;
            }
            [$name, $arg] = array_pad(explode(':', $r, 2), 2, null);
            $name = strtolower(trim($name));
            $args = $arg === null ? [] : str_getcsv($arg, ',', '"', '\\');
            switch ($name) {
                case 'required': case 'present': case 'accepted':
                    $required = true;
                    if ($name === 'accepted') {
                        $s->type = 'boolean';
                    }
                    break;
                case 'string': case 'alpha': case 'alpha_dash': case 'alpha_num': case 'ascii': case 'lowercase': case 'uppercase': case 'hex_color': case 'timezone': case 'current_password': case 'password':
                    $s->type = 'string';
                    if ($name === 'password' || $name === 'current_password') {
                        $s->format = 'password';
                    }
                    break;
                case 'integer': case 'int': case 'digits': case 'digits_between':
                    $s->type = 'integer';
                    break;
                case 'numeric': case 'decimal':
                    $s->type = 'number';
                    break;
                case 'boolean': case 'bool': case 'declined':
                    $s->type = 'boolean';
                    break;
                case 'array': case 'list':
                    $s->type = $name === 'list' || $args === [] ? 'array' : 'object';
                    if ($s->type === 'object') {
                        $s->properties = new \stdClass();
                        foreach ($args as $k) {
                            $s->properties->{$k} = new \stdClass();
                        }
                    }
                    break;
                case 'json':
                    $s->type = 'string';
                    break;
                case 'email':
                    $s->type = 'string';
                    $s->format = 'email';
                    break;
                case 'url': case 'active_url':
                    $s->type = 'string';
                    $s->format = 'uri';
                    break;
                case 'uuid':
                    $s->type = 'string';
                    $s->format = 'uuid';
                    break;
                case 'ulid':
                    $s->type = 'string';
                    break;
                case 'ip': case 'ipv4':
                    $s->type = 'string';
                    $s->format = 'ipv4';
                    break;
                case 'ipv6':
                    $s->type = 'string';
                    $s->format = 'ipv6';
                    break;
                case 'date': case 'date_format': case 'after': case 'before': case 'after_or_equal': case 'before_or_equal':
                    $s->type = 'string';
                    $s->format ??= ($name === 'date_format' && $args && !preg_match('/[HhGgis]/', $args[0])) ? 'date' : 'date-time';
                    break;
                case 'file': case 'image': case 'mimes': case 'mimetypes': case 'extensions': case 'dimensions':
                    $file = true;
                    $s->type = 'string';
                    $s->format = 'binary';
                    break;
                case 'in':
                    $s->enum = array_map(static fn ($x) => is_numeric($x) && ($s->type ?? '') !== 'string' ? $x + 0 : $x, $args);
                    break;
                case 'regex':
                    if ($arg !== null) {
                        $s->pattern = preg_replace('~^(.)(.*)\1[a-zA-Z]*$~s', '$2', $arg);
                    }
                    break;
                case 'min': case 'max': case 'size': case 'between':
                    $sizes[] = [$name, $args];
                    break;
            }
        }
        foreach ($sizes as [$name, $args]) {
            $type = $s->type ?? 'string';
            if (($s->format ?? '') === 'binary') {
                continue;
            }
            [$kmin, $kmax] = match ($type) {
                'string' => ['minLength', 'maxLength'],
                'array' => ['minItems', 'maxItems'],
                default => ['minimum', 'maximum'],
            };
            $num = static fn ($x) => is_numeric($x) ? $x + 0 : null;
            $a = $num($args[0] ?? null);
            $b = $num($args[1] ?? null);
            if ($a === null) {
                continue;
            }
            if ($name === 'min' || $name === 'size' || $name === 'between') {
                $s->{$kmin} = $a;
            }
            if ($name === 'max' || $name === 'size') {
                $s->{$kmax} = $a;
            }
            if ($name === 'between' && $b !== null) {
                $s->{$kmax} = $b;
            }
        }
        if (!isset($s->type)) {
            $s->type = 'string';
        }

        return [$s, $required, $file];
    }

    /** "address.city", "items.*.sku" into an object schema (the npm package's setField). */
    public static function setField(\stdClass $root, string $field, \stdClass $leaf, bool $required): void
    {
        $parts = array_values(array_filter(explode('.', $field), static fn ($x) => $x !== ''));
        $node = $root;
        foreach ($parts as $i => $part) {
            $last = $i === count($parts) - 1;
            if ($part === '*') {
                if (($node->type ?? null) !== 'array') {
                    $node->type = 'array';
                    unset($node->properties, $node->required);
                }
                $node->items ??= new \stdClass();
                if ($last) {
                    foreach (get_object_vars($leaf) as $k => $v) {
                        $node->items->{$k} = $v;
                    }
                }
                $node = $node->items;
                continue;
            }
            if (($node->type ?? null) !== 'object') {
                $node->type = 'object';
            }
            $node->properties ??= new \stdClass();
            $nextIsArray = ($parts[$i + 1] ?? null) === '*';
            $child = $node->properties->{$part} ??= ($last ? new \stdClass() : (object) ['type' => $nextIsArray ? 'array' : 'object']);
            if ($last) {
                foreach (get_object_vars($leaf) as $k => $v) {
                    $child->{$k} = $v;
                }
            }
            if ($required && !in_array($part, $node->required ?? [], true)) {
                $node->required = [...($node->required ?? []), $part];
            }
            $node = $child;
        }
    }
}
