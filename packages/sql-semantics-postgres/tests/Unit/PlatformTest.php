<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisContext;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;
use SqlSemantics\Platform\PostgreSql\Platform;

#[CoversClass(Platform::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(Productions::class)]
final class PlatformTest extends TestCase
{
    public function testSharedReturnsSingletonInstance(): void
    {
        self::assertSame(Platform::shared(), Platform::shared());
    }

    public function testProfileResolvesRequestedGrammarRelease(): void
    {
        $profile = Platform::shared()->profile('pg-16.6', null, ParameterStyle::Native);

        self::assertSame(GrammarRelease::PostgreSql166, $profile->grammar);
    }

    public function testParserCachesParserPerProfile(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile('pg-17.2', null, ParameterStyle::Native);

        self::assertSame($platform->parser($profile), $platform->parser($profile));
    }

    public function testProductionsCachesProductionTablePerProfile(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile('pg-17.2', null, ParameterStyle::Native);

        self::assertSame($platform->productions($profile), $platform->productions($profile));
    }

    public function testContextPrependsPgTempToSearchPath(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile('pg-17.2', null, ParameterStyle::Native);
        $ctx = $platform->context($profile, ['app', 'public'], [], true);

        self::assertSame(['pg_temp', 'app', 'public'], $ctx->catalog->searchPath);
        self::assertSame('app', $ctx->catalog->defaultSchema);
    }
}
