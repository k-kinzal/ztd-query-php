<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

#[CoversClass(Analyzer::class)]
final class AnalyzerTest extends TestCase
{
    public function testAnalyzeProducesStatementAnalysisForSelect(): void
    {
        $sql = 'SELECT 1 AS x';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $catalog = new Catalog([], ['pg_temp', 'public'], false, true, 'public');
        $platform = Platform::shared();
        $productions = $platform->productions($platform->profile('pg-17.2', null, ParameterStyle::Native));
        $analysis = Analyzer::analyze($tree, $sql, $catalog, $productions);

        self::assertSame(StatementKind::Select, $analysis->kind);
        $shape = $analysis->shape;
        self::assertNotNull($shape);
        self::assertSame(['x'], array_map(static fn ($f): ?string => $f->name, $shape->fields));
    }

    public function testFirstStmtFindsInnerStatementNode(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1');
        $stmt = Analyzer::firstStmt($tree);

        self::assertNotNull($stmt);
        self::assertSame('SelectStmt', $stmt->name);
    }

    public function testDispatchStmtHandlesSelectStatement(): void
    {
        $sql = 'SELECT 1';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $stmt = Analyzer::firstStmt($tree);
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        Analyzer::dispatchStmt($stmt, $scope, $builder, $sql);

        self::assertSame(StatementKind::Select, $builder->build()->kind);
    }

    public function testDispatchDdlOrControlHandlesCreateTable(): void
    {
        $sql = 'CREATE TABLE t (id INT)';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $stmt = Analyzer::firstStmt($tree);
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        Analyzer::dispatchDdlOrControl($stmt, $scope, $builder, $sql);

        self::assertSame(StatementKind::CreateTable, $builder->build()->kind);
    }

    public function testBindControlOrObjectHandlesTransaction(): void
    {
        $sql = 'BEGIN';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $stmt = Analyzer::firstStmt($tree);
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        Analyzer::bindControlOrObject($stmt, $scope, $builder);

        self::assertSame(StatementKind::Transaction, $builder->build()->kind);
    }
}
