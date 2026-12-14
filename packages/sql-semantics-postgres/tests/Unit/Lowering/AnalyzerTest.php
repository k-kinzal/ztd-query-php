<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\BindingVerifier;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\ProductionLedger;
use SqlSemantics\Platform\PostgreSql\Lowering\Productions;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\Platform\PostgreSql\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

#[CoversClass(Analyzer::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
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
