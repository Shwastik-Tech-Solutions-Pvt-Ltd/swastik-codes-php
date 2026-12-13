<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * The source text of a function or method, comments taken out, for reading what
 * a handler or a middleware does (the fields it reads, the statuses it answers,
 * the header it checks). Read from the file reflection names, the way
 * TypeSchema reads `use` lines: only files PHP itself loaded the code from,
 * at most 1 MB each, read once. Nothing is ever executed.
 *
 * @internal
 */
final class Source
{
    private const MAX_FILE = 1_000_000;
    private const MAX_FN = 60_000;

    /** @var array<string, list<string>|false> */
    private static array $files = [];
    /** @var array<string, string> */
    private static array $cache = [];

    public static function of(?\ReflectionFunctionAbstract $fn): string
    {
        if ($fn === null || $fn->isInternal()) {
            return '';
        }
        $file = $fn->getFileName();
        $start = $fn->getStartLine();
        $end = $fn->getEndLine();
        if (!is_string($file) || $file === '' || !$start || !$end || str_contains($file, "eval()'d")) {
            return '';
        }
        $key = $file . ':' . $start . ':' . $end;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $lines = self::lines($file);
        if ($lines === false) {
            return self::$cache[$key] = '';
        }
        $text = implode('', array_slice($lines, $start - 1, $end - $start + 1));
        if (strlen($text) > self::MAX_FN) {
            $text = substr($text, 0, self::MAX_FN);
        }

        return self::$cache[$key] = self::stripComments($text);
    }

    /** A class's method, by name; '' when it has none. */
    public static function ofMethod(string|object $class, string $method): string
    {
        try {
            if (!method_exists($class, $method)) {
                return '';
            }

            return self::of(new \ReflectionMethod($class, $method));
        } catch (\Throwable) {
            return '';
        }
    }

    /** @return list<string>|false */
    private static function lines(string $file): array|false
    {
        if (array_key_exists($file, self::$files)) {
            return self::$files[$file];
        }
        if (!is_file($file) || !is_readable($file) || (int) @filesize($file) > self::MAX_FILE) {
            return self::$files[$file] = false;
        }
        $lines = @file($file);

        return self::$files[$file] = is_array($lines) ? $lines : false;
    }

    /** Comments out (the code stays, strings included). */
    public static function stripComments(string $code): string
    {
        $prefixed = !preg_match('/^\s*<\?php/', $code);
        try {
            $tokens = @token_get_all($prefixed ? "<?php " . $code : $code);
        } catch (\Throwable) {
            return $code;
        }
        $out = '';
        foreach ($tokens as $t) {
            if (is_array($t)) {
                if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                    $out .= str_contains($t[1], "\n") ? "\n" : ' ';
                    continue;
                }
                $out .= $t[1];
            } else {
                $out .= $t;
            }
        }

        return $prefixed ? (string) substr($out, 6) : $out;
    }
}
