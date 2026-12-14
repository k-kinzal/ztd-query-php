<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FunctionCallBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(ExprBinder::class)]
#[UsesClass(FunctionCallBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(VisibleRelation::class)]
final class ExprBinderTest extends TestCase
{
    public function testBindResolvesLiteralAndColumnExpressions(): void
    {
        $sql = 'SELECT 42';
        $expr = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('a_expr')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        [$type] = ExprBinder::bind($expr, $scope, $builder, $sql, null);

        self::assertSame(TypeCategory::Integer, $type->category);
    }

    public function testBindParametersInFindsDollarParameters(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT $1, $2');
        $builder = new StatementAnalysisBuilder(new Span(0, 13));

        ExprBinder::bindParametersIn($tree, $builder);

        self::assertCount(2, $builder->build()->parameters);
    }

    public function testInferOutputNameFollowsPostgresRules(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');

        self::assertSame('id', ExprBinder::inferOutputName($parser->parse('SELECT u.id')->find('a_expr')[0]));
        self::assertSame('count', ExprBinder::inferOutputName($parser->parse('SELECT count(*)')->find('a_expr')[0]));
        self::assertSame('?column?', ExprBinder::inferOutputName($parser->parse('SELECT 1 + 2')->find('a_expr')[0]));
    }

    public function testBindCompositeEvaluatesBooleanOperators(): void
    {
        $sql = 'SELECT 1 = 1';
        $expr = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('a_expr')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        [$type] = ExprBinder::bindComposite($expr, $scope, $builder, $sql, null);

        self::assertSame(TypeCategory::Boolean, $type->category);
    }

    public function testBindTypecastUsesTargetType(): void
    {
        $sql = 'SELECT 1::text';
        $expr = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('a_expr')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        [$type] = ExprBinder::bindTypecast($expr, $scope, $builder, $sql, null);

        self::assertSame(TypeCategory::Text, $type->category);
    }

    public function testBindFuncExprInfersCountAndLower(): void
    {
        $sql = 'SELECT count(*)';
        $expr = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('func_expr')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        [$type, $nullability] = ExprBinder::bindFuncExpr($expr, $scope, $builder, $sql, null);

        self::assertSame(TypeCategory::Integer, $type->category);
        self::assertSame(Nullability::NonNull, $nullability);
    }

    public function testBindFuncExprTypesCatalogFunctionsByTheirArguments(): void
    {
        $sql = "SELECT upper('a'), upper(1), pg_catalog.length('a'), app.length('a'), to_char(1, $1)";
        $exprs = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('func_expr');
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        self::assertSame('text', ExprBinder::bindFuncExpr($exprs[0], $scope, $builder, $sql, null)[0]->declaredType);
        self::assertSame(TypeCategory::Unknown, ExprBinder::bindFuncExpr($exprs[1], $scope, $builder, $sql, null)[0]->category);
        self::assertSame('integer', ExprBinder::bindFuncExpr($exprs[2], $scope, $builder, $sql, null)[0]->declaredType);
        self::assertSame(TypeCategory::Unknown, ExprBinder::bindFuncExpr($exprs[3], $scope, $builder, $sql, null)[0]->category);
        self::assertSame('text', ExprBinder::bindFuncExpr($exprs[4], $scope, $builder, $sql, null)[0]->declaredType);
        self::assertCount(1, $builder->build()->parameters);
    }

    public function testBindColumnRefBindsQualifiedColumn(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))
            ->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl));
        $colRef = (new PostgreSqlParser('pg-17.2'))->parse('SELECT u.id FROM users u')->find('columnref')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, 24));

        ExprBinder::bindColumnRef($colRef, $scope, $builder, null);

        self::assertCount(1, $builder->build()->columnReferences);
        self::assertFalse($builder->build()->hasErrors());
    }

    public function testBindQualifiedColumnReportsUnknownQualifier(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, 8));

        ExprBinder::bindQualifiedColumn('ghost', 'id', new Span(0, 8), $scope, $builder);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testBindUnqualifiedColumnReportsUnknownColumn(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))
            ->withRelation(new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl));
        $builder = new StatementAnalysisBuilder(new Span(0, 7));

        ExprBinder::bindUnqualifiedColumn('missing', new Span(0, 7), $scope, $builder, null);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testSingleColumnRefReturnsColumnRefOnlyForBareRef(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');

        self::assertNotNull(ExprBinder::singleColumnRef($parser->parse('SELECT a')->find('a_expr')[0]));
        self::assertNull(ExprBinder::singleColumnRef($parser->parse('SELECT a + b')->find('a_expr')[0]));
    }

    public function testTopLevelFuncNameExtractsFunctionName(): void
    {
        $expr = (new PostgreSqlParser('pg-17.2'))->parse('SELECT lower(a)')->find('a_expr')[0];

        self::assertSame('lower', ExprBinder::topLevelFuncName($expr));
    }

    public function testIsBooleanOperatorRecognizesComparisonAndLogicalOps(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');

        self::assertTrue(ExprBinder::isBooleanOperator($parser->parse('SELECT 1 = 2')->find('a_expr')[0]));
        self::assertFalse(ExprBinder::isBooleanOperator($parser->parse('SELECT 1 + 2')->find('a_expr')[0]));
    }
}
