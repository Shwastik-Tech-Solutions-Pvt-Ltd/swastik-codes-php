<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * JSON values as the package keeps them: objects are \stdClass (so key order and
 * empty objects survive), lists are PHP lists.
 *
 * @internal
 */
final class Json
{
    public const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public static function decode(string $json): mixed
    {
        return json_decode($json, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    public static function encode(mixed $value, bool $pretty = false): string
    {
        return json_encode($value, self::FLAGS | ($pretty ? JSON_PRETTY_PRINT : 0));
    }

    /**
     * PHP values → the tree form: associative arrays become objects, lists stay lists.
     * An empty array is a list; use new \stdClass() for an empty object.
     */
    public static function tree(mixed $v, int $depth = 0): mixed
    {
        if ($depth > 64) {
            return null;
        }
        if ($v instanceof \JsonSerializable) {
            $v = $v->jsonSerialize();
        }
        if (is_array($v)) {
            if (array_is_list($v)) {
                return array_map(static fn ($x) => self::tree($x, $depth + 1), $v);
            }
            $o = new \stdClass();
            foreach ($v as $k => $x) {
                $o->{(string) $k} = self::tree($x, $depth + 1);
            }

            return $o;
        }
        if ($v instanceof \stdClass) {
            $o = new \stdClass();
            foreach (get_object_vars($v) as $k => $x) {
                $o->{(string) $k} = self::tree($x, $depth + 1);
            }

            return $o;
        }
        if ($v instanceof \UnitEnum) {
            return $v instanceof \BackedEnum ? $v->value : $v->name;
        }
        if ($v instanceof \DateTimeInterface) {
            return $v->format(\DateTimeInterface::RFC3339);
        }
        if (is_object($v)) {
            return self::tree(get_object_vars($v), $depth + 1) ?: new \stdClass();
        }

        return $v;
    }

    /** A deep copy of a tree. */
    public static function copy(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            $o = new \stdClass();
            foreach (get_object_vars($v) as $k => $x) {
                $o->{$k} = self::copy($x);
            }

            return $o;
        }
        if (is_array($v)) {
            return array_map([self::class, 'copy'], $v);
        }

        return $v;
    }

    /** A shallow copy of an object (JavaScript's { ...o }); anything else gives an empty object. */
    public static function spread(mixed $v): \stdClass
    {
        return $v instanceof \stdClass ? clone $v : new \stdClass();
    }

    /** JavaScript truthiness. */
    public static function truthy(mixed $v): bool
    {
        if (is_float($v) && is_nan($v)) {
            return false;
        }

        return !($v === null || $v === false || $v === 0 || $v === 0.0 || $v === '');
    }

    /** JavaScript's String(v). */
    public static function str(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            if (is_nan($v)) {
                return 'NaN';
            }
            if (is_infinite($v)) {
                return $v > 0 ? 'Infinity' : '-Infinity';
            }
            if (floor($v) === $v && abs($v) < 1e21) {
                return sprintf('%.0f', $v);
            }

            return json_encode($v);
        }
        if (is_array($v)) {
            return implode(',', array_map(static fn ($x) => $x === null ? '' : self::str($x), $v));
        }

        return '[object Object]';
    }

    public static function get(mixed $o, string $k): mixed
    {
        return $o instanceof \stdClass && property_exists($o, $k) ? $o->{$k} : null;
    }

    public static function isObject(mixed $v): bool
    {
        return $v instanceof \stdClass;
    }

    /** @return array<string, mixed> */
    public static function entries(mixed $o): array
    {
        if (!$o instanceof \stdClass) {
            return [];
        }
        $out = [];
        foreach (get_object_vars($o) as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }
}
