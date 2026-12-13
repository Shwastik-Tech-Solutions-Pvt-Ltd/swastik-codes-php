<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * What a handler's own code says about its request and its responses, for the
 * routes nothing declares (no FormRequest, no DTO, no #[Doc]):
 *
 * - Laravel `$request->validate([...])`, `$this->validate($request, [...])` and
 *   `Validator::make($request->all(), [...])` rule arrays (literals only),
 * - fields it reads: Laravel `$request->input('q')`, `->integer('page', 1)`, `->boolean()`,
 *   `->file('photo')`, `->header('X-Tenant-Id')`, `$request->name`; Symfony
 *   `$request->query->getInt('page')`, `->request->get()`, `->getPayload()->get()`,
 *   `->headers->get()`, `->files->get()`; PSR-7 `getQueryParams()['q']`,
 *   `getParsedBody()['name']`, `getUploadedFiles()['photo']`, `getHeaderLine()`;
 *   `$_GET`, `$_POST`, `$_FILES`; `$data['x']` after `$data = $request->all()`
 *   / `json_decode($request->getContent(), true)` / `getParsedBody()`,
 * - the statuses it answers (`response()->json($x, 201)`, `abort(404)`, `findOrFail`,
 *   `Response::HTTP_CREATED`, `withStatus(201)`, `createNotFoundException()`...).
 *
 * A cast or the accessor gives the type (`(int)`, `->integer()`, `getInt()`), a
 * default the example, and `if (!$name) abort(400)` makes the field required.
 * Text only: nothing is executed.
 *
 * @internal
 */
final class Infer
{
    private const STD_HEADERS = '/^(?:authorization|content-type|content-length|accept(?:-.*)?|user-agent|host|cookie|origin|referer|referrer|connection|x-forwarded-.*|x-real-ip|if-.*|cache-control|pragma|x-requested-with|x-csrf-token|x-xsrf-token)$/i';
    private const NOT_FIELDS = ['query', 'request', 'headers', 'files', 'cookies', 'attributes', 'server', 'user', 'route', 'method', 'ip', 'session', 'json', 'all', 'input', 'validated', 'safe', 'only', 'except', 'merge', 'path', 'url', 'fullUrl', 'container', 'redirector'];
    private const BODY_METHODS = ['post', 'put', 'patch'];

    /**
     * @param array<string, string|null> $requestVars request parameter name → its class ('request' => Illuminate\Http\Request::class)
     * @return array{query?: array<string, array<string, mixed>>, header?: array<string, array<string, mixed>>, body?: array<string, array<string, mixed>>, files?: list<string>, auth?: string}
     */
    public static function request(string $src, array $requestVars, string $method): array
    {
        if ($src === '') {
            return [];
        }
        $names = array_map(static fn ($n) => preg_quote($n, '/'), array_keys($requestVars));
        $names = array_values(array_unique([...$names, 'request', 'req']));
        $R = '(?:\$(?:' . implode('|', $names) . ')\b|\brequest\s*\(\s*\))\s*->\s*';
        $laravel = (bool) array_filter($requestVars, static fn ($c) => is_string($c) && is_a($c, 'Illuminate\Http\Request', true));
        $inputWhere = in_array($method, self::BODY_METHODS, true) ? 'body' : 'query';
        $out = [];
        $add = static function (string $where, string $name, string $type, int $at, ?string $extra = null) use (&$out, $src): void {
            if ($name === '' || !preg_match('/^[\w.\-\[\]]+$/', $name)) {
                return;
            }
            if ($where === 'header' && preg_match(self::STD_HEADERS, $name)) {
                return;
            }
            if ($where === 'files') {
                if (!in_array($name, $out['files'] ?? [], true)) {
                    $out['files'][] = $name;
                }

                return;
            }
            $s = self::typeOf($type, $src, $at, $extra);
            $info = ['schema' => $s['schema'], 'required' => self::isRequired($src, $at, $name)];
            if (array_key_exists('default', $s)) {
                $info['example'] = $s['default'];
                $info['schema']->default = $s['default'];
            }
            $prev = $out[$where][$name] ?? null;
            if ($prev === null || (($prev['schema']->type ?? 'string') === 'string' && ($info['schema']->type ?? 'string') !== 'string')) {
                if ($prev !== null) {
                    $info['required'] = $info['required'] || $prev['required'];
                }
                $out[$where][$name] = $info;
            } elseif ($info['required']) {
                $out[$where][$name]['required'] = true;
            }
        };
        $q = '\s*\(\s*(?<q>[\'"])([^\'"]+)\k<q>\s*(?:,\s*([^,()]+(?:\([^()]*\))?))?';

        // Symfony: $request->query->getInt('page'), ->request->get(), ->headers->get(), ->files->get()
        if (preg_match_all('/' . $R . '(query|request|headers|files|cookies)\s*->\s*(get|getInt|getBoolean|getString|getAlpha|getAlnum|getDigits|getEnum|has|all|filter)' . $q . '/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $bag = $m[1][0];
                $where = ['query' => 'query', 'request' => 'body', 'headers' => 'header', 'files' => 'files', 'cookies' => ''][$bag];
                if ($where !== '') {
                    $add($where, $m[4][0], $bag === 'files' ? 'file' : $m[2][0], $m[0][1], $m[5][0] ?? null);
                }
            }
        }
        // Symfony: $request->getPayload()->get('name')
        if (preg_match_all('/' . $R . 'getPayload\s*\(\s*\)\s*->\s*(get|getInt|getBoolean|getString|getAlpha|getAlnum|getDigits|getEnum|has|all|filter)' . $q . '/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $add('body', $m[3][0], $m[1][0], $m[0][1], $m[4][0] ?? null);
            }
        }
        // PSR-7: getQueryParams()['q'], getParsedBody()['name'], getUploadedFiles()['photo'], getHeaderLine('X-Tenant-Id')
        if (preg_match_all('/' . $R . '(getQueryParams|getParsedBody|getUploadedFiles)\s*\(\s*\)\s*\[\s*([\'"])([^\'"]+)\2\s*\]/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $where = ['getQueryParams' => 'query', 'getParsedBody' => 'body', 'getUploadedFiles' => 'files'][$m[1][0]];
                $add($where, $m[3][0], 'get', $m[0][1]);
            }
        }
        if (preg_match_all('/' . $R . '(getHeaderLine|getHeader|hasHeader)' . $q . '/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $add('header', $m[3][0], 'get', $m[0][1]);
            }
        }
        // Laravel: $request->input('q'), ->integer('page', 1), ->file('photo'), ->header('X-Tenant-Id')
        if (preg_match_all('/' . $R . '(input|get|post|json|query|integer|int|float|boolean|bool|string|str|date|enum|enums|array|collect|has|filled|missing|exists|file|hasFile|header|hasHeader)' . $q . '/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $fn = $m[1][0];
                $where = match ($fn) {
                    'query' => 'query',
                    'post' => 'body',
                    'json' => 'body',
                    'file', 'hasFile' => 'files',
                    'header', 'hasHeader' => 'header',
                    default => $inputWhere,
                };
                $add($where, $m[3][0], $fn, $m[0][1], $m[4][0] ?? null);
            }
        }
        // Laravel: $request->name (dynamic properties)
        if ($laravel && preg_match_all('/' . $R . '([a-z_]\w*)\b(?!\s*(?:\(|->|::))/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                if (!in_array($m[1][0], self::NOT_FIELDS, true)) {
                    $add($inputWhere, $m[1][0], 'get', $m[0][1]);
                }
            }
        }
        // $data = $request->all() / json_decode($request->getContent(), true) / getParsedBody(); then $data['name']
        $vars = [];
        if (preg_match_all('/\$(\w+)\s*=\s*(?:\(array\)\s*)?(?:' . $R . '(all|input|json|post|getParsedBody|toArray|getQueryParams|query)\s*\(\s*\)|' . $R . '(request|query)\s*->\s*all\s*\(\s*\)|' . $R . 'getPayload\s*\(\s*\)\s*->\s*all\s*\(\s*\)|json_decode\s*\(\s*' . $R . 'getContent\s*\(\s*\))/', $src, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $m) {
                $fn = ($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? '');
                $vars[$m[1]] = in_array($fn, ['getQueryParams', 'query'], true) ? 'query' : ($fn === 'all' || $fn === 'input' ? $inputWhere : 'body');
            }
        }
        foreach (['_GET' => 'query', '_POST' => 'body', '_FILES' => 'files', '_REQUEST' => $inputWhere] as $super => $where) {
            $vars[$super] = $where;
        }
        foreach ($vars as $var => $where) {
            if (preg_match_all('/\$' . preg_quote($var, '/') . '\s*\[\s*([\'"])([^\'"]+)\1\s*\]/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($mm as $m) {
                    $add($where, $m[2][0], 'get', $m[0][1]);
                }
            }
        }
        if (preg_match_all('/\$_SERVER\s*\[\s*[\'"]HTTP_(\w+)[\'"]\s*\]/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $add('header', implode('-', array_map(static fn ($w) => ucfirst(strtolower($w)), explode('_', $m[1][0]))), 'get', $m[0][1]);
            }
        }

        return $out;
    }

    /** @return array{schema: \stdClass, default?: mixed} */
    private static function typeOf(string $accessor, string $src, int $at, ?string $arg): array
    {
        $type = match ($accessor) {
            'integer', 'int', 'getInt', 'getDigits' => 'integer',
            'float' => 'number',
            'boolean', 'bool', 'getBoolean', 'has', 'filled', 'missing', 'exists' => 'boolean',
            'array', 'collect', 'all', 'enums' => 'array',
            'file', 'hasFile' => 'file',
            default => 'string',
        };
        if (in_array($accessor, ['has', 'filled', 'missing', 'exists', 'hasFile', 'hasHeader'], true)) {
            $type = $accessor === 'hasFile' ? 'file' : 'string';
        }
        $before = substr($src, max(0, $at - 24), min(24, $at));
        if (preg_match('/(?:\(\s*int(?:eger)?\s*\)|\bintval\s*\(|\babsint\s*\()\s*$/', $before)) {
            $type = 'integer';
        } elseif (preg_match('/(?:\(\s*(?:float|double)\s*\)|\bfloatval\s*\()\s*$/', $before)) {
            $type = 'number';
        } elseif (preg_match('/(?:\(\s*bool(?:ean)?\s*\)|\bboolval\s*\()\s*$/', $before)) {
            $type = 'boolean';
        }
        $s = match ($type) {
            'file' => (object) ['type' => 'string', 'format' => 'binary'],
            'array' => (object) ['type' => 'array', 'items' => new \stdClass()],
            default => (object) ['type' => $type],
        };
        if ($accessor === 'date') {
            $s->format = 'date-time';
        }
        $out = ['schema' => $s];
        $arg = $arg !== null ? trim($arg) : null;
        if (($accessor === 'enum' || $accessor === 'getEnum') && $arg !== null && preg_match('/^\\\\?([\w\\\\]+)::class$/', $arg, $m)) {
            // the enum class: resolved later by the caller's context (Handler)
            $s->{'x-enum-class'} = $m[1];
            $arg = null;
        }
        if ($arg === null || $arg === '') {
            // $request->query('page') ?? 1
            $after = substr($src, $at, 300);
            if (preg_match('/^[^;?]*?\)\s*(?:\[[^\]]*\]|\])?\s*\?\?\s*([^;),\]]+)/', $after, $m)) {
                $arg = trim($m[1]);
            }
        }
        if ($arg !== null && $arg !== '' && $type !== 'file') {
            $v = self::literal($arg);
            if ($v !== null) {
                $out['default'] = $v;
                if ($type === 'string' && !is_string($v)) {
                    $s->type = is_bool($v) ? 'boolean' : (is_int($v) ? 'integer' : 'number');
                }
            }
        }

        return $out;
    }

    /** `if (!$name) abort(400)`, `if (empty($name)) return response(..., 422)` after `$name = <read>`. */
    private static function isRequired(string $src, int $at, string $field): bool
    {
        $before = substr($src, max(0, $at - 60), min(60, $at));
        $reject = '(?:\b(?:abort|abort_if|abort_unless)\s*\(\s*4(?:00|22)\b|\b4(?:00|22)\b|HTTP_(?:BAD_REQUEST|UNPROCESSABLE_ENTITY|UNPROCESSABLE_CONTENT)|BadRequest|UnprocessableEntity|ValidationException|InvalidArgumentException)';
        if (preg_match('/\$(\w+)\s*=\s*(?:\(\s*\w+\s*\)\s*)?(?:\w+\s*\(\s*)?$/', $before, $m)) {
            $v = preg_quote($m[1], '/');
            if (preg_match('/if\s*\(\s*(?:!\s*(?:isset\s*\(\s*)?\$' . $v . '\b|empty\s*\(\s*\$' . $v . '\s*\)|\$' . $v . '\s*===?\s*(?:null|\'\'|"")|(?:null|\'\'|"")\s*===?\s*\$' . $v . '\b|is_null\s*\(\s*\$' . $v . '\s*\))[^{;]*\)\s*\{?[^}]{0,200}?' . $reject . '/s', substr($src, $at, 1500))) {
                return true;
            }
        }
        $f = preg_quote($field, '/');
        // if (!$request->has('name')) abort(400)
        return (bool) preg_match('/if\s*\(\s*!\s*\$\w+\s*->\s*(?:has|filled|hasFile)\s*\(\s*[\'"]' . $f . '[\'"]\s*\)\s*\)\s*\{?[^}]{0,200}?' . $reject . '/s', $src);
    }

    /** A PHP literal: 1, 1.5, 'x', "x", true, false, null (null → null). */
    public static function literal(string $s): mixed
    {
        $s = trim($s);
        if (preg_match('/^-?\d+$/', $s)) {
            return (int) $s;
        }
        if (preg_match('/^-?\d*\.\d+$/', $s)) {
            return (float) $s;
        }
        if (preg_match('/^\'((?:[^\'\\\\]|\\\\.)*)\'$/s', $s, $m)) {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $m[1]);
        }
        if (preg_match('/^"((?:[^"\\\\$]|\\\\.)*)"$/s', $s, $m)) {
            return stripcslashes($m[1]);
        }
        $l = strtolower($s);
        if ($l === 'true' || $l === 'false') {
            return $l === 'true';
        }

        return null;
    }

    // ---- inline validation rules ------------------------------------------------

    /**
     * The literal rule array of `$request->validate([...])`, `request()->validate([...])`,
     * `$this->validate($request, [...])`, `->validateWithBag('bag', [...])` or
     * `Validator::make($data, [...])`. Rules it cannot read without running code are left out.
     *
     * @return array<string, list<string>>|null
     */
    public static function inlineRules(string $src, ?string $context = null): ?array
    {
        if (!preg_match('/(?:->\s*validate(?:WithBag)?|\bValidator::make|\bvalidator)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $rules = [];
        $found = false;
        $offset = 0;
        while (preg_match('/(->\s*validate(?:WithBag)?|\bValidator::make|\bvalidator)\s*\(/', $src, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $pos = $m[0][1] + strlen($m[0][0]);
            $offset = $pos;
            $args = self::splitTop($src, $pos, ')');
            if ($args === null) {
                continue;
            }
            $kind = $m[1][0];
            $want = str_contains($kind, 'validate') && !str_contains($kind, 'WithBag') ? null : 1;
            foreach ($args as $i => $a) {
                $a = trim($a);
                if (!str_starts_with($a, '[')) {
                    continue;
                }
                if ($want !== null && $i !== $want) {
                    continue;
                }
                $parsed = self::arrayLiteral($a);
                if (!is_array($parsed) || array_is_list($parsed)) {
                    continue;
                }
                foreach ($parsed as $field => $r) {
                    $list = self::ruleList($r, $context);
                    if ($list !== null && is_string($field)) {
                        $rules[$field] = $list;
                        $found = true;
                    }
                }
                break;
            }
        }

        return $found ? $rules : null;
    }

    /** @return list<string>|null */
    private static function ruleList(mixed $r, ?string $context): ?array
    {
        if (is_string($r)) {
            return explode('|', $r);
        }
        if (!is_array($r)) {
            return null;
        }
        $out = [];
        foreach ($r as $x) {
            if (is_string($x)) {
                $out[] = $x;
            } elseif (is_array($x) && isset($x['__expr'])) {
                foreach (self::exprRule((string) $x['__expr'], $context) as $y) {
                    $out[] = $y;
                }
            }
        }

        return $out;
    }

    /** Rule::in([...]), new Enum(Status::class), File::image(), Password::min(8)... → rule strings. @return list<string> */
    private static function exprRule(string $e, ?string $context): array
    {
        $e = trim($e);
        if (preg_match('/^(?:\\\\?[\w\\\\]*\\\\)?Rule::in\s*\((.*)\)$/s', $e, $m)) {
            $args = self::splitTop($m[1] . ')', 0, ')') ?? [];
            $vals = [];
            foreach ($args as $a) {
                $a = trim($a);
                $v = str_starts_with($a, '[') ? self::arrayLiteral($a) : self::literal($a);
                foreach (is_array($v) ? $v : [$v] as $x) {
                    if (is_scalar($x)) {
                        $vals[] = is_bool($x) ? ($x ? '1' : '0') : (string) $x;
                    }
                }
            }

            return $vals ? ['in:' . implode(',', array_map(static fn ($x) => str_contains($x, ',') ? '"' . $x . '"' : $x, $vals))] : [];
        }
        if (preg_match('/^(?:new\s+(?:\\\\?[\w\\\\]*\\\\)?Enum|(?:\\\\?[\w\\\\]*\\\\)?Rule::enum)\s*\(\s*\\\\?([\w\\\\]+)::class/', $e, $m)) {
            $cls = TypeSchema::resolveClass($m[1], $context);
            if (enum_exists($cls) && is_subclass_of($cls, \BackedEnum::class)) {
                $vals = array_map(static fn ($c) => (string) $c->value, $cls::cases());
                $first = $cls::cases()[0] ?? null;

                return [$first !== null && is_int($first->value) ? 'integer' : 'string', 'in:' . implode(',', $vals)];
            }

            return [];
        }
        if (preg_match('/^(?:new\s+)?(?:\\\\?[\w\\\\]*\\\\)?(?:File|ImageFile)\b|Rule::(?:file|imageFile)\s*\(/', $e)) {
            return ['file'];
        }
        if (preg_match('/^(?:new\s+)?(?:\\\\?[\w\\\\]*\\\\)?Password\b/', $e)) {
            $out = ['string', 'password'];
            if (preg_match('/Password::min\s*\(\s*(\d+)/', $e, $m)) {
                $out[] = 'min:' . $m[1];
            }

            return $out;
        }
        if (preg_match('/^(?:\\\\?[\w\\\\]*\\\\)?Rule::(date|numeric|email|array)\s*\(/', $e, $m)) {
            return [$m[1]];
        }

        return [];
    }

    /**
     * Split the arguments (or array items) at depth 0, from $pos to the matching $close.
     *
     * @return list<string>|null
     */
    private static function splitTop(string $s, int $pos, string $close): ?array
    {
        $depth = 0;
        $parts = [];
        $cur = '';
        $n = strlen($s);
        for ($i = $pos; $i < $n; $i++) {
            $c = $s[$i];
            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                while ($j < $n && $s[$j] !== $c) {
                    $j += $s[$j] === '\\' ? 2 : 1;
                }
                $cur .= substr($s, $i, $j - $i + 1);
                $i = $j;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    if ($c !== $close) {
                        return null;
                    }
                    if (trim($cur) !== '' || $parts) {
                        $parts[] = $cur;
                    }

                    return array_values(array_filter($parts, static fn ($p) => trim($p) !== ''));
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $c;
        }

        return null;
    }

    /** A PHP array literal `[...]` → an array; values that are not literals become ['__expr' => text]. */
    public static function arrayLiteral(string $s): mixed
    {
        $s = trim($s);
        if (!str_starts_with($s, '[')) {
            return null;
        }
        $items = self::splitTop($s, 1, ']');
        if ($items === null) {
            return null;
        }
        $out = [];
        foreach ($items as $item) {
            $kv = self::splitArrow($item);
            $val = self::value(trim($kv[1] ?? $kv[0]));
            if (count($kv) === 2) {
                $k = self::literal(trim($kv[0]));
                if (!is_string($k) && !is_int($k)) {
                    continue;
                }
                $out[$k] = $val;
            } else {
                $out[] = $val;
            }
        }

        return $out;
    }

    private static function value(string $v): mixed
    {
        if (str_starts_with($v, '[')) {
            return self::arrayLiteral($v);
        }
        $lit = self::literal($v);
        if ($lit !== null || strtolower($v) === 'null') {
            return $lit;
        }

        return ['__expr' => $v];
    }

    /** @return array{0: string, 1?: string} */
    private static function splitArrow(string $item): array
    {
        $depth = 0;
        $n = strlen($item);
        for ($i = 0; $i < $n - 1; $i++) {
            $c = $item[$i];
            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                while ($j < $n && $item[$j] !== $c) {
                    $j += $item[$j] === '\\' ? 2 : 1;
                }
                $i = $j;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
            } elseif ($depth === 0 && $c === '=' && $item[$i + 1] === '>') {
                return [substr($item, 0, $i), substr($item, $i + 2)];
            }
        }

        return [$item];
    }

    // ---- responses ---------------------------------------------------------------

    /** @return list<int> the statuses the code answers, in the order they appear */
    public static function statuses(string $src): array
    {
        if ($src === '') {
            return [];
        }
        $found = [];
        $patterns = [
            '/\bresponse\s*\(\s*\)\s*->\s*json\s*\((.*?),\s*(\d{3})\s*[,)]/s' => 2,
            '/\bresponse\s*\((?!\s*\))(.*?),\s*(\d{3})\s*[,)]/s' => 2,
            '/\bnew\s+\\\\?(?:[\w\\\\]*\\\\)?(?:Json|Http)?Response\s*\((.*?),\s*(\d{3})\s*[,)]/s' => 2,
            '/->\s*json\s*\(([^;]*?),\s*(\d{3})\s*[,)]/s' => 2,
            '/->\s*(?:setStatusCode|withStatus|status)\s*\(\s*()(\d{3})\b/' => 2,
            '/\bhttp_response_code\s*\(\s*()(\d{3})\b/' => 2,
            '/\babort\s*\(\s*()(\d{3})\b/' => 2,
            '/\babort_(?:if|unless)\s*\(([^;]*?),\s*(\d{3})\b/s' => 2,
        ];
        foreach ($patterns as $re => $g) {
            if (preg_match_all($re, $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                foreach ($mm as $m) {
                    if (substr_count($m[1][0] ?? '', ';') > 0) {
                        continue;
                    }
                    $found[$m[$g][1]] = (int) $m[$g][0];
                }
            }
        }
        if (preg_match_all('/\b(?:\\\\?[\w\\\\]*\\\\)?(?:Json)?Response::HTTP_(\w+)/', $src, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($mm as $m) {
                $c = 'Symfony\Component\HttpFoundation\Response::HTTP_' . $m[1][0];
                $code = defined($c) ? constant($c) : (self::HTTP_NAMES[$m[1][0]] ?? null);
                if (is_int($code)) {
                    $found[$m[1][1]] = $code;
                }
            }
        }
        $named = [
            '/->\s*noContent\s*\(|\bStatusCodeInterface::STATUS_NO_CONTENT\b/' => 204,
            '/\b(?:NotFoundHttpException|ModelNotFoundException|createNotFoundException|findOrFail|firstOrFail)\b/' => 404,
            '/\b(?:AccessDeniedHttpException|AccessDeniedException|createAccessDeniedException|AuthorizationException|denyAccessUnlessGranted)\b|->\s*authorize\s*\(|\bGate::authorize\s*\(/' => 403,
            '/\bBadRequestHttpException\b/' => 400,
            '/\bConflictHttpException\b/' => 409,
            '/\b(?:UnprocessableEntityHttpException|ValidationException)\b/' => 422,
        ];
        foreach ($named as $re => $code) {
            if (preg_match($re, $src, $m, PREG_OFFSET_CAPTURE)) {
                $found[$m[0][1]] = $code;
            }
        }
        ksort($found);
        $out = [];
        foreach ($found as $code) {
            if ($code >= 100 && $code <= 599 && !in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out;
    }

    private const HTTP_NAMES = ['OK' => 200, 'CREATED' => 201, 'ACCEPTED' => 202, 'NO_CONTENT' => 204, 'BAD_REQUEST' => 400, 'UNAUTHORIZED' => 401, 'FORBIDDEN' => 403, 'NOT_FOUND' => 404, 'CONFLICT' => 409, 'UNPROCESSABLE_ENTITY' => 422, 'TOO_MANY_REQUESTS' => 429];
}
