<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(ExprClauseBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(TypeMapper::class)]
final class ExprClauseBinderTest extends TestCase
{
    public function testBindGroupByReportsOutOfRangeOrdinal(): void
    {
        $sql = 'SELECT 1 AS a GROUP BY 2';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $groupClause = $tree->find('group_clause')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $shape = new RowShape([new Field('a', new Span(7, 8), TypeHint::unknown(), Nullability::NonNull)], true);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        ExprClauseBinder::bindGroupBy($groupClause, $scope, $shape, $builder, $sql);
        $analysis = $builder->build();

        self::assertTrue($analysis->hasErrors());
        self::assertSame(DiagnosticCode::InvalidOrdinal, $analysis->diagnostics[0]->code);
    }

    public function testBindOrderByAcceptsValidOrdinal(): void
    {
        $sql = 'SELECT 1 AS a ORDER BY 1';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $sortClause = $tree->find('sort_clause')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $shape = new RowShape([new Field('a', new Span(7, 8), TypeHint::unknown(), Nullability::NonNull)], true);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        ExprClauseBinder::bindOrderBy($sortClause, $scope, $shape, $builder, $sql);

        self::assertFalse($builder->build()->hasErrors());
    }

    public function testBindClauseExpressionsBindsWhereParameters(): void
    {
        $sql = 'SELECT 1 WHERE $1 = 1';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $where = $tree->find('where_clause')[0];
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        ExprClauseBinder::bindClauseExpressions($where, $scope, $builder, $sql);

        self::assertCount(1, $builder->build()->parameters);
    }

    public function testCheckOrdinalDetectsIntegerOrdinalAndRange(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1 ORDER BY 5');
        $expr = $tree->find('sortby')[0]->find('a_expr')[0];
        $shape = new RowShape([new Field('a', new Span(7, 8), TypeHint::unknown(), Nullability::NonNull)], true);
        $builder = new StatementAnalysisBuilder(new Span(0, 19));

        self::assertTrue(ExprClauseBinder::checkOrdinal($expr, $shape, $builder, 'ORDER BY'));
        self::assertTrue($builder->build()->hasErrors());
    }
}
