<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\JoinCoalescer;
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

#[CoversClass(FromBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(JoinCoalescer::class)]
#[UsesClass(SelectBinder::class)]
final class FromBinderTest extends TestCase
{
    public function testBindFromClauseAddsVisibleRelations(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'SELECT id FROM users u';
        $from = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('from_clause')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $bound = FromBinder::bindFromClause($from, $scope, $builder, $sql);

        self::assertTrue($bound->hasLocalAlias('u'));
    }

    public function testBindTableRefBindsTableReference(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'SELECT * FROM users';
        $ref = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('table_ref')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $bound = FromBinder::bindTableRef($ref, $scope, $builder, $sql);

        self::assertTrue($bound->hasLocalAlias('users'));
    }

    public function testResolveRelationResolvesDeclaredTable(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, 5));

        [$tableRef, $visible] = FromBinder::resolveRelation(new QualifiedName(null, 'users'), 'u', new Span(0, 5), $scope, $builder, false);

        self::assertSame('u', $visible->alias);
        self::assertSame('public', $tableRef->declaration?->name->schema);
    }

    public function testExtractAliasReadsAliasAndColumnAliases(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT * FROM (SELECT 1) AS sub(x)');
        $optAlias = $tree->find('opt_alias_clause')[0];
        [$alias, $colAliases] = FromBinder::extractAlias($optAlias);

        self::assertSame('sub', $alias);
        self::assertSame(['x'], $colAliases);
    }

    public function testBindRelationRefAddsTableToScope(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT * FROM users');
        $relExpr = $tree->find('relation_expr')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, 19));

        $bound = FromBinder::bindRelationRef($relExpr, null, $scope, $builder);

        self::assertTrue($bound->hasLocalAlias('users'));
    }

    public function testBindDerivedTableBindsSubqueryWithAlias(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'SELECT * FROM (SELECT 1 AS a) AS s';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $tableRef = $tree->find('table_ref')[0];
        $sub = $tree->find('select_with_parens')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $bound = FromBinder::bindDerivedTable($tableRef, $sub, $scope, $builder, $sql);

        self::assertTrue($bound->hasLocalAlias('s'));
    }

    public function testBindFuncTableBindsTableFunction(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'SELECT * FROM generate_series(1, 3) AS g(n)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $tableRef = $tree->find('table_ref')[0];
        $funcTable = $tree->find('func_table')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $bound = FromBinder::bindFuncTable($tableRef, $funcTable, $scope, $builder, $sql);

        self::assertTrue($bound->hasLocalAlias('g'));
    }

    public function testBindJoinedTableMarksLeftJoinRightSideNullable(): void
    {
        $a = new TableDeclaration(
            new QualifiedName('public', 'a'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $b = new TableDeclaration(
            new QualifiedName('public', 'b'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$a, $b], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'SELECT * FROM a LEFT JOIN b ON a.id = b.id';
        $joined = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('joined_table')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $bound = FromBinder::bindJoinedTable($joined, $scope, $builder, $sql);

        self::assertCount(2, $bound->relations);
        self::assertFalse($bound->relations[0]->nullable);
        self::assertTrue($bound->relations[1]->nullable);
    }

    public function testBindJoinQualBindsOnCondition(): void
    {
        $a = new TableDeclaration(
            new QualifiedName('public', 'a'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $b = new TableDeclaration(
            new QualifiedName('public', 'b'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = (new Scope(new Catalog([$a, $b], ['pg_temp', 'public'], false, true, 'public')))
            ->withRelation(new VisibleRelation('a', VisibleRelation::shapeOf($a), null, false, $a))
            ->withRelation(new VisibleRelation('b', VisibleRelation::shapeOf($b), null, false, $b));
        $sql = 'SELECT * FROM a JOIN b ON a.id = b.id';
        $qual = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('join_qual')[0];
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        FromBinder::bindJoinQual($qual, $scope, $builder, $sql);

        self::assertCount(2, $builder->build()->columnReferences);
    }

    public function testCollectTableRefsFlattensCommaList(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1 FROM a, b, c');
        $fromList = $tree->find('from_list')[0];

        self::assertCount(3, FromBinder::collectTableRefs($fromList));
    }

    public function testApplyColumnAliasesRenamesVisibleRelationColumns(): void
    {
        $rel = new VisibleRelation(
            's',
            new RowShape([new Field('old', new Span(0, 3), TypeHint::unknown(), Nullability::NonNull)], true),
        );
        $renamed = FromBinder::applyColumnAliases($rel, ['renamed']);

        self::assertSame(['renamed'], array_map(static fn ($f): ?string => $f->name, $renamed->shape->fields));
    }
}
