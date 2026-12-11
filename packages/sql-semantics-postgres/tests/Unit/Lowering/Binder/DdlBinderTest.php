<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\SchemaEffectKind;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\PostgreSql\Lowering\Analyzer;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\OverlayBuilder;

#[CoversClass(DdlBinder::class)]
final class DdlBinderTest extends TestCase
{
    public function testBindCreateTableRecordsCreateTableEffect(): void
    {
        $sql = 'CREATE TABLE users (id INT PRIMARY KEY, name TEXT)';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindCreateTable($stmt, $builder);
        $overlay = $builder->build();

        self::assertCount(1, $overlay->schemaEffects);
        self::assertSame(SchemaEffectKind::CreateTable, $overlay->schemaEffects[0]->kind);
    }

    public function testBindCreateTableAsRecordsEffectFromQueryShape(): void
    {
        $sql = 'CREATE TABLE copy_t AS SELECT 1 AS id';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        DdlBinder::bindCreateTableAs($stmt, $scope, $builder, $sql);
        $overlay = $builder->build();

        self::assertCount(1, $overlay->schemaEffects);
        self::assertSame(SchemaEffectKind::CreateTable, $overlay->schemaEffects[0]->kind);
    }

    public function testBindCreateViewRecordsViewEffect(): void
    {
        $sql = 'CREATE VIEW v AS SELECT 1 AS id';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        DdlBinder::bindCreateView($stmt, $scope, $builder, $sql, false);
        $overlay = $builder->build();

        self::assertCount(1, $overlay->schemaEffects);
        self::assertSame(SchemaEffectKind::CreateView, $overlay->schemaEffects[0]->kind);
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
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindAlterTable($stmt, $scope, $builder);
        $overlay = $builder->build();

        self::assertCount(1, $overlay->schemaEffects);
        self::assertSame(SchemaEffectKind::AlterTable, $overlay->schemaEffects[0]->kind);
        self::assertCount(1, $overlay->schemaEffects[0]->addedColumns);
    }

    public function testBindRenameRecordsRenameEffect(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'ALTER TABLE users RENAME TO accounts';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindRename($stmt, $scope, $builder);
        $overlay = $builder->build();

        self::assertCount(1, $overlay->schemaEffects);
        self::assertSame(SchemaEffectKind::AlterTable, $overlay->schemaEffects[0]->kind);
        self::assertSame('accounts', $overlay->schemaEffects[0]->renamedTo?->name);
    }

    public function testBindDropRecordsDropTableEffect(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $sql = 'DROP TABLE users';
        $stmt = Analyzer::firstStmt((new PostgreSqlParser('pg-17.2'))->parse($sql));
        self::assertNotNull($stmt);
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindDrop($stmt, $scope, $builder);
        $overlay = $builder->build();

        self::assertCount(1, $overlay->schemaEffects);
        self::assertSame(SchemaEffectKind::DropTable, $overlay->schemaEffects[0]->kind);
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
        $builder = new OverlayBuilder(new Span(0, strlen($sql)));

        DdlBinder::bindCreateIndex($stmt, $scope, $builder);

        self::assertCount(1, $builder->build()->tableReferences);
    }

    public function testRecordObjectRefAddsTableReference(): void
    {
        $decl = new TableDeclaration(new QualifiedName('public', 'users'), RelationKind::BaseTable, []);
        $scope = new Scope(new Catalog([$decl], ['pg_temp', 'public'], false, true, 'public'));
        $builder = new OverlayBuilder(new Span(0, 5));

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
}
