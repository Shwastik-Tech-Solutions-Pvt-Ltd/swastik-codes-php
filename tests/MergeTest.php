<?php

declare(strict_types=1);

namespace SwastikCodes\Tests;

use PHPUnit\Framework\TestCase;
use SwastikCodes\Docs;
use SwastikCodes\Docs\Json;
use SwastikCodes\Docs\Merge;

/** The merge must match the npm package's output (tests/data/fixtures.expected.json), key order included. */
final class MergeTest extends TestCase
{
    public function testMergeMatchesNpm(): void
    {
        $fx = Json::decode((string) file_get_contents(__DIR__ . '/data/fixtures.json'));
        $before = Json::encode($fx);
        $warnings = [];
        Docs::$logger = static function (string $m) use (&$warnings): void {
            $warnings[] = $m;
        };
        try {
            $cfg = Merge::check($fx->config, 'test');
        } finally {
            Docs::$logger = null;
        }
        $got = (object) [
            'spec' => Merge::mergeSpec($fx->spec, $cfg),
            'swagger2' => Merge::mergeSpec($fx->swagger2, (object) ['servers' => [(object) ['url' => 'https://new.example.com/v2/']]]),
            'empty' => Merge::mergeSpec($fx->spec, new \stdClass()),
        ];
        self::assertSame($before, Json::encode($fx), 'mergeSpec changed its input');
        $want = Json::encode(Json::decode((string) file_get_contents(__DIR__ . '/data/fixtures.expected.json')));
        // Byte-equal compact JSON: same values and the same key order as npm.
        self::assertSame($want, Json::encode($got));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('"logo" cannot be changed', $warnings[0]);
    }

    public function testArraysWork(): void
    {
        $out = Docs::mergeSpec(['openapi' => '3.0.3', 'info' => ['title' => 'A'], 'paths' => new \stdClass()], ['title' => 'Example Store API', 'theme' => ['palette' => 'ocean', 'accent' => 'red']]);
        self::assertSame('{"openapi":"3.0.3","info":{"title":"Example Store API"},"paths":{},"x-swc":{"palette":"ocean"}}', Json::encode($out));
    }

    public function testUnknownPaletteAndCustomCssAreIgnored(): void
    {
        Docs::$logger = static fn () => null;
        $cfg = Merge::check((object) ['theme' => (object) ['palette' => 'neon', 'css' => 'body{}'], 'brand' => 'x', 'footer' => 'y'], 't');
        Docs::$logger = null;
        $out = Merge::mergeSpec((object) ['openapi' => '3.0.3'], $cfg);
        self::assertFalse(isset($out->{'x-swc'}));
        self::assertFalse(isset($out->brand));
    }
}
