<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(Platform::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Productions::class)]
final class PlatformTest extends TestCase
{
    public function testSharedReturnsSingleton(): void
    {
        self::assertSame(Platform::shared(), Platform::shared());
    }

    public function testProfileResolvesDefaultAndExplicitVersion(): void
    {
        $platform = Platform::shared();
        $default = $platform->profile(null, null, ParameterStyle::Native);
        $explicit = $platform->profile('sqlite-3.47.2', null, ParameterStyle::Named);

        self::assertSame(GrammarRelease::Sqlite3472, $default->grammar);
        self::assertSame(ParameterStyle::Named, $explicit->parameters);
    }

    public function testParserCachesInstancePerProfile(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);

        self::assertSame($platform->parser($profile), $platform->parser($profile));
    }

    public function testProductionsLoadsReleaseTable(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $prods = $platform->productions($profile);

        self::assertSame($prods, $platform->productions($profile));
    }

    public function testContextBuildsDefaultSearchPath(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $ctx = $platform->context($profile, null, [], true);

        self::assertSame('main', $ctx->catalog->defaultSchema);
        self::assertSame(['temp', 'main'], $ctx->catalog->searchPath);
    }
}
