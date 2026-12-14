<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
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
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\BindingVerifier;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;
use SqlSemantics\Platform\MySql\Lowering\Productions;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Platform\MySql\Statement;

#[CoversClass(LegacySelectBinder::class)]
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
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
final class LegacySelectBinderTest extends TestCase
{
    public function testBindSelectHandlesMySql57Select(): void
    {
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $node = DdlBinder::findDescendant(Platform::shared()->parser($profile)->parse('SELECT 1 AS a'), ['select']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->legacyBinder()->bindSelect($node, new Scope(Platform::shared()->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindSelectOpensBranchScopesForUnion(): void
    {
        $profile = new LanguageProfile(GrammarRelease::MySql5651);
        $node = DdlBinder::findDescendant(Platform::shared()->parser($profile)->parse('SELECT 1 AS a UNION SELECT 2'), ['select']);
        self::assertNotNull($node);
        $builder = new StatementAnalysisBuilder();

        $shape = (new SelectBinder($builder))->legacyBinder()->bindSelect($node, new Scope(Platform::shared()->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
        self::assertSame([QueryScopeKind::SetOperationBranch, QueryScopeKind::SetOperationBranch], array_map(static fn ($s) => $s->kind, $builder->build()->scopes));
    }

    public function testBindUnionBindsEveryBranch(): void
    {
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $node = DdlBinder::findDescendant(Platform::shared()->parser($profile)->parse('SELECT 1 AS a UNION SELECT 2 UNION SELECT 3'), ['opt_union_clause']);
        self::assertNotNull($node);
        $builder = new StatementAnalysisBuilder();

        $shape = (new SelectBinder($builder))->legacyBinder()->bindUnion($node, new Scope(Platform::shared()->context($profile, null, [], true)->catalog));

        self::assertCount(1, $shape->fields ?? []);
        self::assertCount(3, $builder->build()->scopes);
    }

    #[TestWith(['5.6.51'])]
    #[TestWith(['5.7.44'])]
    public function testBindSpecificationBindsFromClauseOfLegacyReleases(string $version): void
    {
        $semantics = new Semantics($version);

        $result = $semantics->inspect('SELECT id FROM users WHERE id > 1', $semantics->context([]));

        self::assertSame([DiagnosticCode::UnknownTable], array_map(static fn ($d) => $d->code, $result->diagnostics()));
        self::assertSame('users', $result->tableReferences()[0]->name->name);
    }

    public function testBindSpecificationHandlesMySql57SelectPart2(): void
    {
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $node = DdlBinder::findDescendant(Platform::shared()->parser($profile)->parse('SELECT 1 AS a'), ['select_part2']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->legacyBinder()->bindSpecification($node, new Scope(Platform::shared()->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape->fields[0]->name);
    }

    #[TestWith([GrammarRelease::MySql5651])]
    #[TestWith([GrammarRelease::MySql5744])]
    public function testBindParenthesizedFactorBindsDerivedTable(GrammarRelease $release): void
    {
        $profile = new LanguageProfile($release);
        $factor = DdlBinder::findDescendant(Platform::shared()->parser($profile)->parse('SELECT * FROM (SELECT 1 AS a) d'), ['table_factor']);
        self::assertNotNull($factor);
        self::assertNotNull(DdlBinder::findDescendant($factor, ['select_derived_union']));

        $scope = (new SelectBinder(new StatementAnalysisBuilder()))->legacyBinder()->bindParenthesizedFactor($factor, new Scope(Platform::shared()->context($profile, null, [], true)->catalog), false);

        self::assertSame('d', $scope->relations[0]->alias);
        self::assertSame('a', $scope->relations[0]->shape->fields[0]->name);
    }

    public function testBindParenthesizedFactorBindsJoinListIntoTheSameScope(): void
    {
        $result = (new Semantics('5.7.44'))->inspect('SELECT 1 FROM (a x, b y)');

        self::assertSame(['a', 'b'], array_map(static fn ($t) => $t->name->name, $result->tableReferences()));
        self::assertSame([QueryScopeKind::Root], array_map(static fn ($s) => $s->kind, $result->scopes()));
    }

    public function testBindDerivedUnionCombinesBranches(): void
    {
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $union = DdlBinder::findDescendant(Platform::shared()->parser($profile)->parse('SELECT * FROM (SELECT 1 AS a UNION SELECT 2) d'), ['select_derived_union']);
        self::assertNotNull($union);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->legacyBinder()->bindDerivedUnion($union, new Scope(Platform::shared()->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    #[TestWith(['SELECT * FROM (SELECT 1 AS a) d', true])]
    #[TestWith(['SELECT * FROM (SELECT 1 AS a UNION SELECT 2) d', true])]
    #[TestWith(['SELECT 1 FROM (a, b)', false])]
    public function testIsDerivedQueryTellsQueriesFromJoinLists(string $sql, bool $expected): void
    {
        $union = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5651))->parse($sql), ['select_derived_union']);
        self::assertNotNull($union);

        self::assertSame($expected, LegacySelectBinder::isDerivedQuery($union));
    }

    #[TestWith(['SELECT * FROM (SELECT 1 AS a) d', 'table_factor'])]
    #[TestWith(['SELECT 1 FROM (a, b)', null])]
    public function testSelectFactorAnswersTheSelectTableFactor(string $sql, ?string $expected): void
    {
        $union = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5744))->parse($sql), ['select_derived_union']);
        self::assertNotNull($union);

        self::assertSame($expected, LegacySelectBinder::selectFactor($union)?->name);
    }

    public function testJoinListAnswersDerivedTableList(): void
    {
        $union = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5744))->parse('SELECT 1 FROM (a, b)'), ['select_derived_union']);
        self::assertNotNull($union);

        self::assertSame('derived_table_list', LegacySelectBinder::joinList($union)?->name);
    }

    public function testPartLooksThroughGroupingNodes(): void
    {
        $spec = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5651))->parse('SELECT * FROM (SELECT 1 UNION SELECT 2 FROM t) d'), ['query_specification']);
        self::assertNotNull($spec);

        self::assertSame('select_item_list', LegacySelectBinder::part($spec, ['select_item_list'])?->name);
        self::assertSame('opt_select_from', LegacySelectBinder::part($spec, ['opt_select_from'])?->name);
        self::assertNull(LegacySelectBinder::part($spec, ['nonexistent']));
    }
}
