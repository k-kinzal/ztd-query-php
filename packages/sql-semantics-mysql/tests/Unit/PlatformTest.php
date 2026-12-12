<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(Platform::class)]
final class PlatformTest extends TestCase
{
    public function testSharedReturnsSingleton(): void
    {
        self::assertSame(Platform::shared(), Platform::shared());
    }

    public function testProfileResolvesVersionAndMode(): void
    {
        $profile = Platform::shared()->profile('8.0.44', Mode::fromString('ANSI_QUOTES'), ParameterStyle::Native);

        self::assertSame(GrammarRelease::MySql8044, $profile->grammar);
        self::assertTrue($profile->lexical->ansiQuotes);
    }

    public function testParserCachesByProfile(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql910);

        self::assertSame($platform->parser($profile), $platform->parser($profile));
    }

    public function testProductionsLoadsReleaseSignatures(): void
    {
        $productions = Platform::shared()->productions(new LanguageProfile(GrammarRelease::MySql910));

        self::assertGreaterThan(2000, count($productions->signatures));
    }

    public function testContextBuildsCatalogWithDefaultSchema(): void
    {
        $profile = new LanguageProfile(GrammarRelease::MySql910);
        $ctx = Platform::shared()->context($profile, null, [], true);

        self::assertSame('(current)', $ctx->catalog->defaultSchema);
    }

    public function testAnalyzeTreeProducesStatementAnalysis(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql910);
        $tree = $platform->parser($profile)->parse('SELECT 1 AS x');
        $analysis = $platform->analyzeTree($tree, $platform->context($profile, null, [], true));

        self::assertSame('x', $analysis->shape?->fields[0]->name);
    }
}
