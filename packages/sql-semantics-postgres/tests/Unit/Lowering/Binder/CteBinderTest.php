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
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

#[CoversClass(CteBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRegistersNonRecursiveAndRecursiveCtes(): void
    {
        $sql = 'WITH RECURSIVE nums(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM nums WHERE n < 5) SELECT n FROM nums';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $withNode = $tree->find('with_clause')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $bound = CteBinder::bindWithClause($withNode, $scope, $builder, $sql);
        $cte = $bound->findCte('nums');

        self::assertNotNull($cte);
        self::assertTrue($cte->recursive);
        self::assertSame(['n'], array_map(static fn ($f): ?string => $f->name, $cte->shape->fields));
    }

    public function testBindOneBindsSingleCteDefinition(): void
    {
        $sql = 'WITH c(a) AS (SELECT 1) SELECT a FROM c';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $cteNode = $tree->find('common_table_expr')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        $cte = CteBinder::bindOne($cteNode, false, $scope, $builder, $sql);

        self::assertNotNull($cte);
        self::assertSame('c', $cte->name);
        self::assertSame(['a'], array_map(static fn ($f): ?string => $f->name, $cte->shape->fields));
    }

    public function testApplyAliasesRenamesShapeColumns(): void
    {
        $shape = new RowShape([new Field('?column?', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull)], true);
        $renamed = CteBinder::applyAliases($shape, ['x']);

        self::assertSame(['x'], array_map(static fn ($f): ?string => $f->name, $renamed->fields));
    }

    public function testExtractCteBodyIdentifiesDataModifyingCtes(): void
    {
        $sql = 'WITH d AS (DELETE FROM t RETURNING id) SELECT id FROM d';
        $prep = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('PreparableStmt')[0];
        [$node, $kind] = CteBinder::extractCteBody($prep);

        self::assertNotNull($node);
        self::assertSame(StatementKind::Delete, $kind);
        self::assertSame([null, StatementKind::Select], CteBinder::extractCteBody(null));
    }

    public function testBindCteBodyPreservesEnclosingStatementKind(): void
    {
        $sql = 'WITH ins AS (INSERT INTO t (id) VALUES (1) RETURNING id) SELECT id FROM ins';
        $prep = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('PreparableStmt')[0];
        [$node, $kind] = CteBinder::extractCteBody($prep);
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, false, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $builder->statementKind = StatementKind::Select;

        $shape = CteBinder::bindCteBody($node, $kind, $scope, $builder, $sql);

        self::assertSame(StatementKind::Select, $builder->statementKind);
        self::assertCount(1, $shape->fields);
        self::assertCount(1, $builder->build()->writeClauses);
    }

    public function testCollectCteNodesFlattensDirectCteList(): void
    {
        $sql = 'WITH a AS (SELECT 1), b AS (SELECT 2) SELECT * FROM a, b';
        $cteList = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('cte_list')[0];

        self::assertCount(2, CteBinder::collectCteNodes($cteList));
    }

    public function testPreseedRecursiveCtesResolvesForwardReference(): void
    {
        $sql = 'WITH RECURSIVE a AS (SELECT x FROM b), b AS (SELECT 1 AS x) SELECT x FROM a';
        $cteNodes = CteBinder::collectCteNodes((new PostgreSqlParser('pg-17.2'))->parse($sql)->find('cte_list')[0]);
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        $seeded = CteBinder::preseedRecursiveCtes($cteNodes, $scope, $sql);
        $cteA = $seeded->findCte('a');

        self::assertNotNull($cteA);
        self::assertSame(['x'], array_map(static fn ($f): ?string => $f->name, $cteA->shape->fields));
    }

    public function testExtractColumnAliasesReadsOptNameList(): void
    {
        $sql = 'WITH c(x, y) AS (SELECT 1, 2) SELECT x, y FROM c';
        $cteNode = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('common_table_expr')[0];

        self::assertSame(['x', 'y'], CteBinder::extractColumnAliases($cteNode));
    }
}
