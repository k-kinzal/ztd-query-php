<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(SelectBinder::class)]
final class SelectBinderTest extends TestCase
{
    public function testExprBinderReturnsSharedInstance(): void
    {
        $binder = new SelectBinder(new StatementAnalysisBuilder());

        self::assertSame($binder->exprBinder(), $binder->exprBinder());
    }

    public function testFromBinderReturnsSharedInstance(): void
    {
        $binder = new SelectBinder(new StatementAnalysisBuilder());

        self::assertSame($binder->fromBinder(), $binder->fromBinder());
    }

    public function testCteBinderReturnsSharedInstance(): void
    {
        $binder = new SelectBinder(new StatementAnalysisBuilder());

        self::assertSame($binder->cteBinder(), $binder->cteBinder());
    }

    public function testClauseBinderReturnsSharedInstance(): void
    {
        $binder = new SelectBinder(new StatementAnalysisBuilder());

        self::assertSame($binder->clauseBinder(), $binder->clauseBinder());
    }

    public function testBindQueryHandlesCteAndUnion(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $stmt = DdlBinder::findDescendant(
            $platform->parser($profile)->parse("WITH cte (a, b) AS (SELECT 1, 'x') SELECT a, b FROM cte UNION ALL SELECT 2, 'y'"),
            ['select_stmt'],
        );
        self::assertNotNull($stmt);

        $builder = new StatementAnalysisBuilder();
        $shape = (new SelectBinder($builder))->bindQuery($stmt, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertNotNull($shape);
        self::assertCount(2, $shape->fields);
        self::assertSame('a', $shape->fields[0]->name);
    }

    public function testUnwrapQueryDescendsThroughSelectStmt(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $stmt = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a'), ['select_stmt']);
        self::assertNotNull($stmt);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->unwrapQuery($stmt, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindQueryExpressionHandlesWithClauseAndOrder(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $expr = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c AS (SELECT 1 AS a) SELECT a FROM c ORDER BY a'), ['query_expression']);
        self::assertNotNull($expr);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindQueryExpression($expr, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindQueryBodyCombinesUnionBranches(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $body = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a UNION SELECT 2'), ['query_expression_body']);
        self::assertNotNull($body);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindQueryBody($body, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindQueryPrimaryHandlesQuerySpecification(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $primary = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a'), ['query_primary']);
        self::assertNotNull($primary);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindQueryPrimary($primary, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindQuerySpecProjectsFields(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $spec = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a, 2 AS b'), ['query_specification']);
        self::assertNotNull($spec);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindQuerySpec($spec, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertCount(2, $shape->fields);
    }

    public function testBindExplicitTableProjectsTableColumns(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE items (id INT PRIMARY KEY, name VARCHAR(50))'), $platform->context($profile, null, [], true));
        $catalog = $platform->context($profile, null, $seed->declarations, true)->catalog;

        $explicit = DdlBinder::findDescendant($parser->parse('TABLE items'), ['explicit_table']);
        self::assertNotNull($explicit);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindExplicitTable($explicit, new Scope($catalog));

        self::assertCount(2, $shape->fields);
    }

    public function testBindValuesConstructorProducesColumnNFields(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse("VALUES ROW(1, 'a'), ROW(2, 'b')"), ['table_value_constructor']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindValuesConstructor($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('column_0', $shape->fields[0]->name);
        self::assertSame('column_1', $shape->fields[1]->name);
    }

    public function testBindValuesRowExtractsRowExpressions(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse("VALUES ROW(1, 'a')"), ['row_value_explicit']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindValuesRow($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertCount(2, $shape->fields);
    }

    public function testBindLegacySelectHandlesMySql57Select(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a'), ['select']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindLegacySelect($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindLegacyUnionHandlesMySql57Union(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a UNION SELECT 2'), ['select']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindLegacyUnion($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape?->fields[0]->name);
    }

    public function testBindLegacySelectPart2HandlesMySql57Spec(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql5744);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 1 AS a'), ['select_part2']);
        self::assertNotNull($node);

        $shape = (new SelectBinder(new StatementAnalysisBuilder()))->bindLegacySelectPart2($node, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame('a', $shape->fields[0]->name);
    }

    public function testCombineSetBranchesReportsArityMismatch(): void
    {
        $platform = Platform::shared();
        $node = $platform->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('SELECT 1');
        $builder = new StatementAnalysisBuilder();
        $left = new RowShape([new Field('a', new Span(0, 1), new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull)], true);
        $right = new RowShape([new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::Unknown), new Field('b', new Span(0, 1), TypeHint::unknown(), Nullability::Unknown)], true);

        (new SelectBinder($builder))->combineSetBranches($left, $right, $node);

        self::assertSame(DiagnosticCode::ColumnCountMismatch, $builder->build()->diagnostics[0]->code);
    }

    public function testAliasMapFromShapeIndexesLowercasedFieldNames(): void
    {
        $shape = new RowShape([new Field('Total', new Span(0, 5), new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull)], true);
        $map = (new SelectBinder(new StatementAnalysisBuilder()))->aliasMapFromShape($shape);

        self::assertArrayHasKey('total', $map);
        self::assertSame(TypeCategory::Integer, $map['total']->type->category);
    }
}
