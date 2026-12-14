<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(CteBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRegistersCteInScope(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $withNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (x, y) AS (SELECT 1, 2) SELECT x, y FROM c'), ['with_clause']);
        self::assertNotNull($withNode);

        $builder = new StatementAnalysisBuilder();
        $scope = (new SelectBinder($builder))->cteBinder()->bindWithClause($withNode, new Scope($platform->context($profile, null, [], true)->catalog));

        $cte = $scope->findCte('c');
        self::assertNotNull($cte);
        self::assertSame('x', $cte->shape->fields[0]->name);
        self::assertSame('y', $cte->shape->fields[1]->name);
    }

    public function testBindOneCteReportsColumnCountMismatch(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (only_one) AS (SELECT 1, 2) SELECT * FROM c'), ['common_table_expr']);
        self::assertNotNull($cteNode);

        $builder = new StatementAnalysisBuilder();
        (new SelectBinder($builder))->cteBinder()->bindOneCte($cteNode, new Scope($platform->context($profile, null, [], true)->catalog), false);

        self::assertSame(DiagnosticCode::ColumnCountMismatch, $builder->build()->diagnostics[0]->code);
    }

    #[TestWith(['WITH RECURSIVE r AS (TABLE r) SELECT 1', "Recursive Common Table Expression 'r' should contain a UNION."])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT a FROM r UNION ALL SELECT 1) SELECT 1', "Recursive Common Table Expression 'r' should have one or more non-recursive query blocks followed by one or more recursive ones."])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT 1 AS a UNION ALL SELECT a FROM r) SELECT 1', null])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT 1 AS a) SELECT 1', null])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT * FROM (SELECT a FROM r) d) SELECT 1', null])]
    #[TestWith(['WITH RECURSIVE r AS (SELECT 1 AS a UNION ALL SELECT r.a FROM r, r AS s) SELECT 1', null])]
    public function testRecursionErrorAnswersTheErrorMySqlRaisesForTheFormOfARecursiveCte(string $sql, ?string $error): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse($sql), ['common_table_expr']);
        self::assertNotNull($cteNode);
        $body = DdlBinder::findDescendant($cteNode, ['query_expression']);
        self::assertNotNull($body);
        $builder = new StatementAnalysisBuilder();
        $binder = (new SelectBinder($builder))->cteBinder();
        $binder->bindOneCte($cteNode, new Scope($platform->context($profile, null, [], true)->catalog), true);

        self::assertSame($error, $binder->recursionError('r', NameCodec::spanOf($cteNode), $body, 1, 0));
        self::assertSame($error === null ? [] : [$error], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }

    public function testQueryBlockOfAnswersTheBranchAReferenceIsInOrNullInsideASubquery(): void
    {
        $builder = new StatementAnalysisBuilder();
        $cte = $builder->openScope(QueryScopeKind::CommonTable, new Span(0, 40));
        $branch = $builder->openScope(QueryScopeKind::SetOperationBranch, new Span(0, 20), $cte);
        $subquery = $builder->openScope(QueryScopeKind::Subquery, new Span(5, 15), $branch);
        $derived = $builder->openScope(QueryScopeKind::DerivedTable, new Span(25, 35), $cte);
        $binder = (new SelectBinder($builder))->cteBinder();

        self::assertSame($cte, $binder->queryBlockOf($cte, $cte));
        self::assertSame($branch, $binder->queryBlockOf($branch, $cte));
        self::assertNull($binder->queryBlockOf($subquery, $cte));
        self::assertNull($binder->queryBlockOf($derived, $cte));
    }

    public function testExtractDerivedColumnsReadsColumnAliasList(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (x, y) AS (SELECT 1, 2) SELECT x, y FROM c'), ['common_table_expr']);
        self::assertNotNull($cteNode);

        $cols = (new SelectBinder(new StatementAnalysisBuilder()))->cteBinder()->extractDerivedColumns($cteNode);

        self::assertSame(['x', 'y'], $cols);
    }

    public function testApplyColumnAliasesRenamesFields(): void
    {
        $renamed = (new SelectBinder(new StatementAnalysisBuilder()))->cteBinder()->applyColumnAliases(
            new RowShape([new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::Unknown)], true),
            ['renamed'],
        );

        self::assertSame('renamed', $renamed->fields[0]->name);
    }

    public function testCheckDuplicateColumnsReportsTheFirstRepeatedName(): void
    {
        $builder = new StatementAnalysisBuilder();
        $binder = (new SelectBinder($builder))->cteBinder();
        $field = static fn (string $name): Field => new Field($name, new Span(0, 1), TypeHint::unknown(), Nullability::Unknown);

        $binder->checkDuplicateColumns(new RowShape([$field('a'), $field('b'), $field('A'), $field('b')], true), new Span(0, 5));
        $binder->checkDuplicateColumns(new RowShape([$field('a'), $field('b')], true), new Span(0, 5));

        self::assertSame(["Duplicate column name 'A'."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
        self::assertSame(DiagnosticCode::DuplicateColumn, $builder->diagnostics[0]->code);
    }
}
