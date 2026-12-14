<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder;
use SqlSemantics\Platform\MySql\Lowering\BindingVerifier;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;
use SqlSemantics\Platform\MySql\Lowering\Productions;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(Platform::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Mode::class)]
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
