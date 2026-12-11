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
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(ExprClauseBinder::class)]
final class ExprClauseBinderTest extends TestCase
{
    public function testBindCastInfersTargetType(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = 'SELECT CAST(id AS TEXT) FROM t';
        $expr = $platform->parser($profile)->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        [$type] = ExprClauseBinder::bindCast($expr, $scope, new OverlayBuilder(), $sql, []);
        self::assertSame(TypeCategory::Text, $type->category);
    }

    public function testBindCaseInfersResultType(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = "SELECT CASE WHEN id > 0 THEN 'yes' ELSE 'no' END FROM t";
        $expr = $platform->parser($profile)->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        [$type] = ExprClauseBinder::bindCase($expr, $scope, new OverlayBuilder(), $sql, []);
        self::assertSame(TypeCategory::Text, $type->category);
    }

    public function testBindCaseBranchesInfersBranchType(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = "SELECT CASE WHEN id > 0 THEN 'yes' ELSE 'no' END FROM t";
        $branches = $platform->parser($profile)->parse($sql)->find('case_exprlist')[0] ?? null;
        self::assertNotNull($branches);
        self::assertSame(TypeCategory::Text, ExprClauseBinder::bindCaseBranches($branches, $scope, new OverlayBuilder(), $sql, [])->category);
    }

    public function testBindFunctionCallInfersReturnType(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = 'SELECT COUNT(id) FILTER (WHERE id > 0) OVER (PARTITION BY id ORDER BY id) FROM t';
        $expr = $platform->parser($profile)->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        [$type] = ExprClauseBinder::bindFunctionCall($expr, $expr->tokens()[0], $scope, new OverlayBuilder(), $sql, []);
        self::assertSame(TypeCategory::Integer, $type->category);
    }

    public function testBindFilterOverBindsFilterAndOverColumns(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = 'SELECT COUNT(id) FILTER (WHERE id > 0) OVER (PARTITION BY id ORDER BY id) FROM t';
        $fo = $platform->parser($profile)->parse($sql)->find('filter_over')[0] ?? null;
        self::assertNotNull($fo);
        $builder = new OverlayBuilder();
        ExprClauseBinder::bindFilterOver($fo, $scope, $builder, $sql, []);
        self::assertNotEmpty($builder->build()->columnReferences);
    }

    public function testBindWindowBindsPartitionAndOrderColumns(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = 'SELECT COUNT(id) OVER (PARTITION BY id ORDER BY id) FROM t';
        $win = $platform->parser($profile)->parse($sql)->find('window')[0] ?? null;
        self::assertNotNull($win);
        $builder = new OverlayBuilder();
        ExprClauseBinder::bindWindow($win, $scope, $builder, $sql, []);
        self::assertNotEmpty($builder->build()->columnReferences);
    }

    public function testBindSortListBindsOrderExpressions(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation(
            new VisibleRelation('t', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true), null, false, $decl),
        );
        $sql = 'SELECT id FROM t ORDER BY id DESC';
        $sort = $platform->parser($profile)->parse($sql)->find('sortlist')[0] ?? null;
        self::assertNotNull($sort);
        $builder = new OverlayBuilder();
        ExprClauseBinder::bindSortList($sort, $scope, $builder, $sql);
        self::assertCount(1, $builder->build()->columnReferences);
    }

    public function testBindInTableResolvesTargetTable(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = new Scope(new Catalog([$decl], ['main'], true, true, 'main'));
        $sql = 'SELECT 1 IN t';
        $tree = $platform->parser($profile)->parse($sql);
        $nm = $tree->find('nm')[0] ?? null;
        $dbnm = $tree->find('dbnm')[0] ?? null;
        self::assertNotNull($nm);
        self::assertNotNull($dbnm);
        $builder = new OverlayBuilder();
        ExprClauseBinder::bindInTable($nm, $dbnm, $scope, $builder);
        self::assertCount(1, $builder->build()->tableReferences);
    }
}
