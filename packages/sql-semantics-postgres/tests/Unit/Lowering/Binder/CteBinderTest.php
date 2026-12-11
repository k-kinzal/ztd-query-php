<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\OverlayBuilder;

#[CoversClass(CteBinder::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRegistersNonRecursiveAndRecursiveCtes(): void
    {
        $sql = 'WITH RECURSIVE nums(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM nums WHERE n < 5) SELECT n FROM nums';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $withNode = $tree->find('with_clause')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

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
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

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
}
