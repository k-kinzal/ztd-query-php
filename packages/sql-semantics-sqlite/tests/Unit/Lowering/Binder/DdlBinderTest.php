<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\Catalog;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(DdlBinder::class)]
final class DdlBinderTest extends TestCase
{
    public function testBindCreateTableEmitsCreateEffect(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT NOT NULL)';
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindCreateTable($cmd, new Scope(new Catalog([], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::CreateTable, $overlay->kind);
        self::assertCount(1, $overlay->schemaEffects);
    }

    public function testBindCreateViewEmitsCreateViewEffect(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $table = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'CREATE VIEW v(x) AS SELECT id FROM t';
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindCreateView($cmd, new Scope(new Catalog([$table], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::CreateView, $overlay->kind);
        self::assertSame('x', $overlay->schemaEffects[0]->declaration?->columns[0]->name);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerAlterStatements(): iterable
    {
        yield 'add column' => ['ALTER TABLE t ADD COLUMN extra TEXT'];
        yield 'drop column' => ['ALTER TABLE t DROP COLUMN name'];
        yield 'rename column' => ['ALTER TABLE t RENAME COLUMN name TO title'];
        yield 'rename table' => ['ALTER TABLE t RENAME TO t2'];
    }

    #[DataProvider('providerAlterStatements')]
    public function testBindAlterTableEmitsAlterEffects(string $sql): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $table = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindAlterTable($cmd, new Scope(new Catalog([$table], ['main'], true, true, 'main')), $builder);
        self::assertCount(1, $builder->build()->schemaEffects);
    }

    /**
     * @return iterable<string, array{string, StatementKind}>
     */
    public static function providerDropStatements(): iterable
    {
        yield 'drop table' => ['DROP TABLE IF EXISTS t', StatementKind::DropTable];
        yield 'drop view' => ['DROP VIEW IF EXISTS v', StatementKind::DropView];
        yield 'drop index' => ['DROP INDEX IF EXISTS idx', StatementKind::DropIndex];
    }

    #[DataProvider('providerDropStatements')]
    public function testBindDropEmitsDropEffects(string $sql, StatementKind $expected): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindDrop($cmd, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder);
        self::assertSame($expected, $builder->build()->kind);
    }

    public function testBindCreateIndexBindsColumnsAndPredicate(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $table = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'CREATE INDEX idx_t ON t (id) WHERE id > 0';
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindCreateIndex($cmd, new Scope(new Catalog([$table], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::CreateIndex, $overlay->kind);
        self::assertFalse($overlay->hasErrors());
    }

    public function testBindCreateTriggerBindsTriggerBodyAndNewOld(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $table = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'CREATE TRIGGER trg AFTER INSERT ON t WHEN NEW.id > 0 BEGIN SELECT NEW.id; END';
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindCreateTrigger($cmd, new Scope(new Catalog([$table], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::Ddl, $overlay->kind);
        self::assertFalse($overlay->hasErrors());
    }

    public function testBindCreateVtabEmitsIncompleteTableDeclaration(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE VIRTUAL TABLE docs USING fts5(title, body)';
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DdlBinder::bindCreateVtab($cmd, new Scope(new Catalog([], ['main'], true, true, 'main')), $builder);
        $overlay = $builder->build();

        self::assertFalse($overlay->schemaEffects[0]->declaration?->complete);
    }

    public function testDeclarationFromShapeConvertsFieldsToColumns(): void
    {
        $shape = new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true);
        $decl = DdlBinder::declarationFromShape(new QualifiedName('main', 'v'), RelationKind::View, $shape, false);

        self::assertCount(1, $decl->columns);
        self::assertSame([], $decl->implicitColumns);
    }

    public function testRecordObjectRefAddsTableReference(): void
    {
        $table = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, []);
        $builder = new OverlayBuilder();
        DdlBinder::recordObjectRef(new QualifiedName(null, 't'), new Span(0, 1), new Scope(new Catalog([$table], ['main'], true, true, 'main')), $builder);
        self::assertCount(1, $builder->build()->tableReferences);
    }
}
