<?php

declare(strict_types=1);

namespace SwastikCodes\Docs;

/**
 * swastik-codes.json applied to an OpenAPI document, exactly as the npm package's
 * mergeSpec does it (tests/data/fixtures.expected.json is its output).
 *
 * @internal
 */
final class Merge
{
    public const LOCKED = ['logo', 'brand', 'branding', 'hideBranding', 'poweredBy', 'runButton', 'hideRunButton', 'favicon', 'footer'];
    /** Colour themes (packages/docs/ui/src/palettes.css). */
    public const PALETTES = ['ocean', 'grape', 'forest', 'sunset', 'rose', 'graphite', 'midnight', 'paper', 'solar'];
    public const KNOWN = ['$schema', 'title', 'version', 'description', 'servers', 'theme', 'tags', 'groups', 'operations', 'hide', 'pages', 'links', 'languages'];
    public const METHODS = ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];
    public const LANGUAGES = ['curl', 'javascript', 'python', 'go', 'php'];

    /** Warns about locked and unknown keys; returns the configuration unchanged. */
    public static function check(mixed $cfg, string $where): \stdClass
    {
        if (!$cfg instanceof \stdClass) {
            throw new \InvalidArgumentException("{$where}: the configuration must be a JSON object");
        }
        foreach (get_object_vars($cfg) as $k => $_) {
            $k = (string) $k;
            if (in_array($k, self::LOCKED, true)) {
                \SwastikCodes\Docs::warn("{$where}: \"{$k}\" cannot be changed: the Swastik Codes logo and the Run in Swastik Codes button are part of the pages. The key is ignored.");
            } elseif (!in_array($k, self::KNOWN, true)) {
                \SwastikCodes\Docs::warn("{$where}: unknown key \"{$k}\" is ignored");
            }
        }

        return $cfg;
    }

    /** "GET /admin/*" or "/internal/*" → a matcher of (method, path). */
    private static function glob(mixed $pattern): \Closure
    {
        $p = trim(Json::str($pattern));
        $sp = strpos($p, ' ');
        $method = null;
        if ($sp !== false && $sp > 0 && preg_match('/^[A-Za-z]+$/', substr($p, 0, $sp))) {
            $method = strtolower(substr($p, 0, $sp));
        }
        $path = $method !== null ? trim(substr($p, $sp + 1)) : $p;
        $re = '~^' . implode('.*', array_map(static fn ($x) => preg_quote($x, '~'), explode('*', $path))) . '$~u';

        return static fn (string $m, string $pth): bool => ($method === null || $method === $m) && preg_match($re, $pth) === 1;
    }

    /** Your OpenAPI document with the configuration applied. Never changes $spec. */
    public static function mergeSpec(\stdClass $spec, ?\stdClass $cfg): \stdClass
    {
        $cfg ??= new \stdClass();
        $g = static fn (string $k) => Json::get($cfg, $k);
        $out = clone $spec;
        $info = Json::spread(Json::get($spec, 'info'));
        foreach (['title', 'version', 'description'] as $k) {
            if (is_string($g($k))) {
                $info->{$k} = $g($k);
            }
        }
        $out->info = $info;

        if (is_array($g('servers'))) {
            $servers = [];
            foreach ($g('servers') as $s) {
                if (!Json::truthy($s) || !is_string(Json::get($s, 'url'))) {
                    continue;
                }
                $e = new \stdClass();
                $e->url = $s->url;
                if (Json::truthy(Json::get($s, 'description'))) {
                    $e->description = Json::str($s->description);
                }
                $servers[] = $e;
            }
            $out->servers = $servers;
            if (Json::get($spec, 'swagger') === '2.0' && $servers) {
                // Swagger 2 has no servers: put the first one into host/basePath.
                $u = parse_url($servers[0]->url);
                if (is_array($u) && isset($u['scheme'], $u['host'])) {
                    $out->host = $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
                    $base = rtrim($u['path'] ?? '/', '/');
                    $out->basePath = $base === '' ? '/' : $base;
                    $out->schemes = [strtolower($u['scheme'])];
                }
            }
        }

        $hide = array_map([self::class, 'glob'], is_array($g('hide')) ? $g('hide') : []);
        $ops = $g('operations') instanceof \stdClass ? $g('operations') : new \stdClass();
        $opGet = static fn (string $k) => property_exists($ops, $k) ? $ops->{$k} : null;
        if ($hide || get_object_vars($ops)) {
            $paths = new \stdClass();
            foreach (Json::entries(Json::get($spec, 'paths')) as $p => $item) {
                $p = (string) $p;
                if (!$item instanceof \stdClass) {
                    continue;
                }
                $next = null;
                foreach (self::METHODS as $m) {
                    $op = Json::get($item, $m);
                    if (!Json::truthy($op)) {
                        continue;
                    }
                    $o = $opGet(strtoupper($m) . ' ' . $p);
                    if (!Json::truthy($o)) {
                        $id = Json::get($op, 'operationId');
                        $o = Json::truthy($id) ? $opGet(Json::str($id)) : $o;
                    }
                    $hidden = Json::get($o, 'hidden') === true;
                    foreach ($hide as $f) {
                        $hidden = $hidden || $f($m, $p);
                    }
                    if (!$hidden && !Json::truthy($o)) {
                        continue;
                    }
                    $next ??= clone $item;
                    if ($hidden) {
                        unset($next->{$m});
                        continue;
                    }
                    $n = Json::spread($op);
                    foreach (['summary', 'description'] as $k) {
                        if (is_string(Json::get($o, $k))) {
                            $n->{$k} = $o->{$k};
                        }
                    }
                    if (is_array(Json::get($o, 'tags'))) {
                        $n->tags = array_map([Json::class, 'str'], $o->tags);
                    }
                    if (is_bool(Json::get($o, 'deprecated'))) {
                        $n->deprecated = $o->deprecated;
                    }
                    $next->{$m} = $n;
                }
                $result = $next ?? $item;
                foreach (self::METHODS as $m) {
                    if (Json::truthy(Json::get($result, $m))) {
                        $paths->{$p} = $result;
                        break;
                    }
                }
            }
            $out->paths = $paths;
        }

        if (Json::truthy($g('tags')) && (is_object($g('tags')) || is_array($g('tags')))) {
            $tags = [];
            foreach (is_array(Json::get($spec, 'tags')) ? $spec->tags : [] as $t) {
                $tags[] = Json::spread($t);
            }
            foreach (Json::entries($g('tags')) as $name => $t) {
                $name = (string) $name;
                if (!$t instanceof \stdClass) {
                    continue;
                }
                $tag = null;
                foreach ($tags as $x) {
                    if (Json::get($x, 'name') === $name) {
                        $tag = $x;
                        break;
                    }
                }
                if ($tag === null) {
                    $tag = (object) ['name' => $name];
                    $tags[] = $tag;
                }
                if (is_string(Json::get($t, 'name'))) {
                    $tag->{'x-displayName'} = $t->name;
                }
                if (is_string(Json::get($t, 'description'))) {
                    $tag->description = $t->description;
                }
            }
            $out->tags = $tags;
        }

        if (is_array($g('groups'))) {
            $groups = [];
            foreach ($g('groups') as $grp) {
                if (!Json::truthy($grp) || !Json::truthy(Json::get($grp, 'name'))) {
                    continue;
                }
                $t = Json::get($grp, 'tags');
                $groups[] = (object) ['name' => Json::str($grp->name), 'tags' => array_map([Json::class, 'str'], is_array($t) ? $t : [])];
            }
            $out->{'x-tagGroups'} = $groups;
        }

        $theme = Json::truthy($g('theme')) ? $g('theme') : new \stdClass();
        $ui = new \stdClass();
        $accent = Json::get($theme, 'accent');
        if (is_string($accent) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $accent)) {
            $ui->accent = $accent;
        }
        $mode = Json::get($theme, 'mode');
        if ($mode === 'light' || $mode === 'dark') {
            $ui->theme = $mode;
        }
        if (in_array(Json::get($theme, 'palette'), self::PALETTES, true)) {
            $ui->palette = $theme->palette;
        }
        if (is_array($g('pages'))) {
            $ui->pages = [];
            foreach ($g('pages') as $pg) {
                if (Json::truthy($pg) && Json::truthy(Json::get($pg, 'title'))) {
                    $body = Json::get($pg, 'body');
                    $ui->pages[] = (object) ['title' => Json::str($pg->title), 'body' => Json::str(Json::truthy($body) ? $body : '')];
                }
            }
        }
        if (is_array($g('links'))) {
            $ui->links = [];
            foreach ($g('links') as $l) {
                if (Json::truthy($l) && Json::truthy(Json::get($l, 'label')) && preg_match('~^(https?:|mailto:|/)~', Json::str(property_exists($l, 'url') ? $l->url : 'undefined'))) {
                    $ui->links[] = (object) ['label' => Json::str($l->label), 'url' => Json::str($l->url)];
                }
            }
        }
        if (is_array($g('languages'))) {
            $ui->languages = array_values(array_filter($g('languages'), static fn ($l) => in_array($l, self::LANGUAGES, true)));
        }
        if (get_object_vars($ui)) {
            $out->{'x-swc'} = $ui;
        } else {
            unset($out->{'x-swc'});
        }

        return $out;
    }
}
