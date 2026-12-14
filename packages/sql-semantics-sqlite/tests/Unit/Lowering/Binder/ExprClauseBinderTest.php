<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(ExprClauseBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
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
        [$type] = ExprClauseBinder::bindCast($expr, $scope, new StatementAnalysisBuilder(), $sql, []);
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
        [$type] = ExprClauseBinder::bindCase($expr, $scope, new StatementAnalysisBuilder(), $sql, []);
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
        self::assertSame(TypeCategory::Text, ExprClauseBinder::bindCaseBranches($branches, $scope, new StatementAnalysisBuilder(), $sql, [])->category);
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
        [$type] = ExprClauseBinder::bindFunctionCall($expr, $expr->tokens()[0], $scope, new StatementAnalysisBuilder(), $sql, []);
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
        $builder = new StatementAnalysisBuilder();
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
        $builder = new StatementAnalysisBuilder();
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
        $builder = new StatementAnalysisBuilder();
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
        $builder = new StatementAnalysisBuilder();
        ExprClauseBinder::bindInTable($nm, $dbnm, $scope, $builder);
        self::assertCount(1, $builder->build()->tableReferences);
    }
}
