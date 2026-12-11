<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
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
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(DmlBinder::class)]
final class DmlBinderTest extends TestCase
{
    public function testBindInsertHandlesUpsertAndReturning(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $sql = "INSERT INTO t (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name RETURNING id";
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DmlBinder::bindInsert($cmd, new Scope(new Catalog([$decl], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::Insert, $overlay->kind);
        self::assertCount(1, $overlay->writeTargets);
        self::assertNotNull($overlay->shape);
        self::assertCount(1, $overlay->shape->fields);
    }

    public function testBindUpdateHandlesFromSetWhereReturning(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $sql = "UPDATE t SET name = 'b' WHERE id = 1 RETURNING id, name";
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DmlBinder::bindUpdate($cmd, new Scope(new Catalog([$decl], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::Update, $overlay->kind);
        self::assertCount(1, $overlay->writeTargets);
        self::assertNotNull($overlay->shape);
        self::assertCount(2, $overlay->shape->fields);
    }

    public function testBindDeleteHandlesWhereAndReturning(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'DELETE FROM t WHERE id = 1 RETURNING id';
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new OverlayBuilder();
        DmlBinder::bindDelete($cmd, new Scope(new Catalog([$decl], ['main'], true, true, 'main')), $builder, $sql);
        $overlay = $builder->build();

        self::assertSame(StatementKind::Delete, $overlay->kind);
        self::assertCount(1, $overlay->writeTargets);
    }

    public function testBindWriteRelationResolvesTargetTable(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $xfull = $platform->parser($profile)->parse('DELETE FROM t AS x')->find('xfullname')[0] ?? null;
        self::assertNotNull($xfull);
        $builder = new OverlayBuilder();
        [$rel, $ref] = DmlBinder::bindWriteRelation($xfull, new Scope(new Catalog([$decl], ['main'], true, true, 'main')), $builder);

        self::assertSame('t', $ref->name->name);
        self::assertSame('x', $rel->alias);
    }

    public function testBindTargetColumnsValidatesTargetList(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $idListOpt = $platform->parser($profile)->parse('INSERT INTO t (id, nope) VALUES (1, 2)')->find('idlist_opt')[0] ?? null;
        $builder = new OverlayBuilder();
        $cols = DmlBinder::bindTargetColumns($idListOpt, $relation, $builder);

        self::assertSame(['id', 'nope'], $cols);
        self::assertTrue($builder->build()->hasErrors());
    }

    public function testBindTargetColumnNodeResolvesValidColumn(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $idListOpt = $platform->parser($profile)->parse('INSERT INTO t (id) VALUES (1)')->find('idlist_opt')[0] ?? null;
        $nm = $idListOpt?->find('nm')[0] ?? null;
        self::assertNotNull($nm);

        self::assertSame('id', DmlBinder::bindTargetColumnNode($nm, $relation, new OverlayBuilder()));
    }

    public function testCheckInsertArityReportsMismatch(): void
    {
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $builder = new OverlayBuilder();
        DmlBinder::checkInsertArity(['id'], $relation, new RowShape([
            new Field('c1', new Span(0, 1), TypeHint::unknown(), Nullability::Unknown),
            new Field('c2', new Span(2, 3), TypeHint::unknown(), Nullability::Unknown),
        ], true), new Span(0, 10), $builder);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testBindSetListBindsAssignedColumns(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation);
        $sql = "UPDATE t SET name = 'x'";
        $setList = $platform->parser($profile)->parse($sql)->find('setlist')[0] ?? null;
        self::assertNotNull($setList);
        $cols = DmlBinder::bindSetList($setList, $relation, $scope, new OverlayBuilder(), $sql);

        self::assertSame(['name'], $cols);
    }

    public function testBindUpsertBindsDoUpdateAndExcluded(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation);
        $sql = "INSERT INTO t (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name";
        $upsert = $platform->parser($profile)->parse($sql)->find('upsert')[0] ?? null;
        self::assertNotNull($upsert);
        $builder = new OverlayBuilder();
        DmlBinder::bindUpsert($upsert, $scope, $relation, $builder, $sql);

        self::assertFalse($builder->build()->hasErrors());
    }

    public function testBindWhereOptRetReturnsReturningShape(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation);
        $sql = 'DELETE FROM t WHERE id = 1 RETURNING id';
        $node = $platform->parser($profile)->parse($sql)->find('where_opt_ret')[0] ?? null;
        $shape = DmlBinder::bindWhereOptRet($node, $scope, new OverlayBuilder(), $sql);

        self::assertNotNull($shape);
        self::assertCount(1, $shape->fields);
    }
}
