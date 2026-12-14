<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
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
use SqlSemantics\TypeHint;

#[CoversClass(SelectBinder::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
final class SelectBinderTest extends TestCase
{
    public function testBindSelectHandlesSelectWithCte(): void
    {
        $sql = 'WITH c(x) AS (SELECT 1) SELECT x FROM c';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $shape = SelectBinder::bindSelect($stmt, $scope, $builder, $sql);

        self::assertSame(['x'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testBindTargetListProducesFields(): void
    {
        $sql = 'SELECT 1 AS a, 2 AS b';
        $targetList = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('target_list')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $shape = SelectBinder::bindTargetList($targetList, $scope, $builder, $sql);

        self::assertSame(['a', 'b'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testBindSelectNoParensHandlesOrderByAndLimit(): void
    {
        $sql = 'SELECT 1 AS a ORDER BY a LIMIT 1';
        $node = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('select_no_parens')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $shape = SelectBinder::bindSelectNoParens($node, $scope, $builder, $sql);

        self::assertSame(['a'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
        self::assertFalse($builder->build()->hasErrors());
    }

    public function testBindSimpleSelectHandlesUnionArityMismatch(): void
    {
        $sql = 'SELECT 1 UNION SELECT 1, 2';
        $simple = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('simple_select')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        SelectBinder::bindSimpleSelect($simple, $scope, $builder, $sql);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testBindSelectCoreBindsFromWhereAndTargets(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'SELECT id FROM users WHERE id > 0';
        $simple = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('simple_select')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $shape = SelectBinder::bindSelectCore($simple, $scope, $builder, $sql);

        self::assertSame(['id'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testBindValuesProducesColumnNNames(): void
    {
        $sql = "VALUES (1, 'a')";
        $values = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('values_clause')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $shape = SelectBinder::bindValues($values, $scope, $builder, $sql);

        self::assertSame(['column1', 'column2'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testBindTargetElementHandlesAliasedExpression(): void
    {
        $sql = 'SELECT 42 AS answer';
        $el = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('target_el')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $field = SelectBinder::bindTargetElement($el, $scope, $builder, $sql);

        self::assertSame('answer', $field->name);
    }

    public function testExpandUnqualifiedStarExpandsAllVisibleRelations(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))
            ->withRelation(new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl));

        [$fields, $complete] = SelectBinder::expandUnqualifiedStar($scope, new Span(0, 1));

        self::assertTrue($complete);
        self::assertCount(1, $fields);
    }

    public function testExpandQualifiedStarExpandsNamedQualifier(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = (new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public')))
            ->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl));
        $builder = new StatementAnalysisBuilder(new Span(0, 3));

        [$fields] = SelectBinder::expandQualifiedStar('u', $scope, $builder, new Span(0, 3));

        self::assertCount(1, $fields);
        self::assertFalse($builder->build()->hasErrors());
    }

    public function testCollectTargetElementsFlattensTargetList(): void
    {
        $targetList = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1, 2, 3')->find('target_list')[0];

        self::assertCount(3, SelectBinder::collectTargetElements($targetList));
    }

    public function testCollectExprListFlattensExprList(): void
    {
        $exprList = (new PostgreSqlParser('pg-17.2'))->parse('VALUES (1, 2, 3)')->find('expr_list')[0];

        self::assertCount(3, SelectBinder::collectExprList($exprList));
    }
}
