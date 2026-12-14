<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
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
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(SelectBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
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
final class SelectBinderTest extends TestCase
{
    public function testExprBinderReturnsSharedInstance(): void
    {
        $binder = new SelectBinder(new StatementAnalysisBuilder());

        self::assertSame($binder->exprBinder(), $binder->exprBinder());
    }

    public function testLegacyBinderReturnsSharedInstance(): void
    {
        $binder = new SelectBinder(new StatementAnalysisBuilder());

        self::assertSame($binder->legacyBinder(), $binder->legacyBinder());
    }

    #[TestWith(['SELECT 1 FROM t ORDER BY 1', 'query_specification'])]
    #[TestWith(['SELECT 1 UNION SELECT 2', null])]
    #[TestWith(['(SELECT 1) ORDER BY 1', null])]
    public function testSingleSpecificationAnswersLoneSelect(string $sql, ?string $expected): void
    {
        $body = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse($sql), ['query_expression_body']);
        self::assertNotNull($body);

        self::assertSame($expected, SelectBinder::singleSpecification($body)?->name);
    }

    public function testBindQuerySpecBindsTrailingOrderByInItsFromScope(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, age INT)');

        $result = $semantics->analyze('SELECT u.id FROM users u ORDER BY u.age LIMIT 1', [$ddl]);

        self::assertSame(['id', 'age'], array_map(static fn ($c) => $c->column?->name, $result->columnReferences()));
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

    #[TestWith(['8.0.44', 'SELECT id FROM items INTO @a'])]
    #[TestWith(['8.4.7', 'SELECT id FROM items WHERE 1 = 1 INTO @a'])]
    #[TestWith(['9.1.0', 'SELECT id FROM items WHERE 1 = 1 INTO @a FOR UPDATE'])]
    #[TestWith(['8.4.7', 'SELECT id FROM items WHERE 1 = 1 FOR UPDATE INTO @a'])]
    #[TestWith(['8.4.7', '(SELECT id FROM items INTO @a)'])]
    public function testUnwrapQueryDescendsThroughSelectWithTrailingInto(string $version, string $sql): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY)')]);

        $statement = $semantics->inspect($sql, $context);

        self::assertSame(StatementKind::Select, $statement->kind());
        self::assertSame([], $statement->diagnostics());
        self::assertSame([['items', TableResolutionKind::Declared]], array_map(static fn ($ref): array => [$ref->name->name, $ref->resolution], $statement->tableReferences()));
        self::assertSame([['id', ColumnResolutionKind::Declared]], array_map(static fn ($ref): array => [$ref->name, $ref->resolution], $statement->columnReferences()));
        self::assertSame(
            array_map(static fn ($field): ?string => $field->name, $semantics->inspect('SELECT id INTO @a FROM items', $context)->fields()),
            array_map(static fn ($field): ?string => $field->name, $statement->fields()),
        );
    }
}
