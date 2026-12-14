<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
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
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(DdlBinder::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
final class DdlBinderTest extends TestCase
{
    public function testBindCreateTableRecordsCreateTableEffect(): void
    {
        $sql = 'CREATE TABLE users (id INT PRIMARY KEY, name TEXT)';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        DdlBinder::bindCreateTable($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->schemaEffects);
        self::assertSame(SchemaEffectKind::CreateTable, $analysis->schemaEffects[0]->kind);
    }

    public function testColumnSourcesListsLikeSourcesPartitionParentsAndInheritedTables(): void
    {
        $parser = new PostgreSqlParser('pg-17.2');
        $names = static fn (string $sql): array => array_map(
            static fn ($node): string => NameCodec::qualifiedName($node)->toString(),
            DdlBinder::columnSources(Analyzer::firstStmt($parser->parse($sql)) ?? throw new LogicException($sql)),
        );

        self::assertSame(['a', 'b'], $names('CREATE TABLE t (LIKE a, x int, LIKE b)'));
        self::assertSame(['app.p'], $names('CREATE TABLE t PARTITION OF app.p DEFAULT'));
        self::assertSame(['a', 'b'], $names('CREATE TABLE t (x int) INHERITS (a, b)'));
        self::assertSame([], $names('CREATE TABLE t (x int)'));
    }

    public function testCheckKeyColumnsReportsTheFirstUndeclaredKeyColumn(): void
    {
        $column = new ColumnDeclaration('id', TypeHint::unknown());
        $builder = new StatementAnalysisBuilder(new Span(0, 1));
        DdlBinder::checkKeyColumns(new TableDeclaration(new QualifiedName(null, 't'), RelationKind::BaseTable, [$column], primaryKey: ['id', 'gone']), new Span(0, 1), $builder);
        $clean = new StatementAnalysisBuilder(new Span(0, 1));
        DdlBinder::checkKeyColumns(new TableDeclaration(new QualifiedName(null, 't'), RelationKind::BaseTable, [$column], primaryKey: ['id']), new Span(0, 1), $clean);

        self::assertSame(['Column "gone" named in key does not exist'], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->build()->diagnostics));
        self::assertSame([], $clean->build()->diagnostics);
    }

    public function testBindCreateTableAsRecordsEffectFromQueryShape(): void
    {
        $sql = 'CREATE TABLE copy_t AS SELECT 1 AS id';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        DdlBinder::bindCreateTableAs($stmt, $scope, $builder, $sql);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->schemaEffects);
        self::assertSame(SchemaEffectKind::CreateTable, $analysis->schemaEffects[0]->kind);
    }

    public function testBindCreateViewRecordsViewEffect(): void
    {
        $sql = 'CREATE VIEW v AS SELECT 1 AS id';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        DdlBinder::bindCreateView($stmt, $scope, $builder, $sql, false);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->schemaEffects);
        self::assertSame(SchemaEffectKind::CreateView, $analysis->schemaEffects[0]->kind);
    }

    public function testBindAlterTableRecordsAddColumn(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'ALTER TABLE users ADD COLUMN email TEXT';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindAlterTable($stmt, $scope, $builder);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->schemaEffects);
        self::assertSame(SchemaEffectKind::AlterTable, $analysis->schemaEffects[0]->kind);
        self::assertCount(1, $analysis->schemaEffects[0]->addedColumns);
    }

    public function testBindRenameRecordsRenameEffect(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'ALTER TABLE users RENAME TO accounts';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindRename($stmt, $scope, $builder);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->schemaEffects);
        self::assertSame(SchemaEffectKind::AlterTable, $analysis->schemaEffects[0]->kind);
        self::assertSame('accounts', $analysis->schemaEffects[0]->renamedTo?->name);
    }

    public function testBindDropRecordsDropTableEffect(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'DROP TABLE users';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindDrop($stmt, $scope, $builder);
        $analysis = $builder->build();

        self::assertCount(1, $analysis->schemaEffects);
        self::assertSame(SchemaEffectKind::DropTable, $analysis->schemaEffects[0]->kind);
    }

    public function testBindCreateIndexRecordsObjectReference(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'CREATE INDEX idx_users_id ON users (id)';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new StatementAnalysisBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindCreateIndex($stmt, $scope, $builder);

        self::assertCount(1, $builder->build()->tableReferences);
    }

    public function testRecordObjectRefAddsTableReference(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new StatementAnalysisBuilder(new Span(0, 5));

        DdlBinder::recordObjectRef(new QualifiedName(null, 'users'), new Span(0, 5), $scope, $builder);

        self::assertCount(1, $builder->build()->tableReferences);
    }

    public function testColumnsFromShapeBuildsColumnDeclarations(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('CREATE VIEW v(a) AS SELECT 1');
        $viewStmt = $tree->find('ViewStmt')[0];
        $shape = new RowShape([new Field('?column?', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull)], true);
        $cols = DdlBinder::columnsFromShape($shape, $viewStmt);

        self::assertCount(1, $cols);
        self::assertSame('a', $cols[0]->name);
    }

    public function testCheckDuplicateColumnsReportsTheFirstRepeatedColumn(): void
    {
        $builder = new StatementAnalysisBuilder(new Span(0, 10));
        $column = static fn (string $name): ColumnDeclaration => new ColumnDeclaration($name, TypeHint::unknown(), Nullability::Unknown);

        DdlBinder::checkDuplicateColumns([$column('a'), $column('b'), $column('a')], new Span(0, 10), $builder);
        DdlBinder::checkDuplicateColumns([$column('A'), $column('a')], new Span(0, 10), $builder);

        self::assertSame(['Column "a" specified more than once'], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }
}
