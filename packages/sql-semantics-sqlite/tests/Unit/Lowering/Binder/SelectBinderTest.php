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
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(SelectBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DmlClauseBinder::class)]
final class SelectBinderTest extends TestCase
{
    public function testBindSelectHandlesWithAndCompoundSelect(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'WITH c(x) AS (SELECT id FROM t) SELECT x FROM c UNION ALL SELECT id FROM t';
        $select = $platform->parser($profile)->parse($sql)->find('select')[0] ?? null;
        self::assertNotNull($select);
        $shape = SelectBinder::bindSelect($select, new Scope(new Catalog([$decl], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertCount(1, $shape->fields);
        self::assertSame('x', $shape->fields[0]->name);
    }

    public function testBindSelectNoWithReportsCompoundArityMismatch(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'SELECT 1 UNION SELECT 1, 2';
        $snw = $platform->parser($profile)->parse($sql)->find('selectnowith')[0] ?? null;
        self::assertNotNull($snw);
        $builder = new StatementAnalysisBuilder();
        SelectBinder::bindSelectNoWith($snw, new Scope(new Catalog([], ['main'], true, true, 'main')), $builder, $sql);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testCompoundBranchesAnswersBranchesLeftToRight(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse('SELECT 1 UNION SELECT 2 EXCEPT SELECT 3');
        $node = $tree->find('selectnowith')[0] ?? null;
        self::assertNotNull($node);

        self::assertSame(['SELECT 1', 'SELECT 2', 'SELECT 3'], array_map(static fn ($n) => trim($n->toString()), SelectBinder::compoundBranches($node)));
    }

    public function testMergeCompoundShapesPreservesLeftNamesAndWidensNullability(): void
    {
        $left = new RowShape([new Field('a', new Span(0, 1), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true);
        $right = new RowShape([new Field('b', new Span(2, 3), new TypeHint(TypeCategory::Text), Nullability::Nullable)], true);
        $merged = SelectBinder::mergeCompoundShapes($left, $right);

        self::assertSame('a', $merged->fields[0]->name);
        self::assertSame(Nullability::Nullable, $merged->fields[0]->nullability);
    }

    public function testBindOneSelectHandlesSelectAndValues(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $sql = 'SELECT id, name FROM t GROUP BY id HAVING id > 0 WINDOW w AS (ORDER BY id) ORDER BY id LIMIT 5';
        $one = $platform->parser($profile)->parse($sql)->find('oneselect')[0] ?? null;
        self::assertNotNull($one);
        $shape = SelectBinder::bindOneSelect($one, new Scope(new Catalog([$decl], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertCount(2, $shape->fields);
    }

    public function testBindPostSelectClausesBindsWhereGroupHaving(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $sql = 'SELECT id FROM t WHERE id > 0 GROUP BY id HAVING id > 0';
        $one = $platform->parser($profile)->parse($sql)->find('oneselect')[0] ?? null;
        self::assertNotNull($one);
        $builder = new StatementAnalysisBuilder();
        SelectBinder::bindPostSelectClauses($one, (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation), VisibleRelation::shapeOf($decl), $builder, $sql);

        self::assertNotEmpty($builder->build()->columnReferences);
    }

    public function testBindWindowOrderLimitBindsWindowOrderAndLimit(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $sql = 'SELECT id FROM t WINDOW w AS (ORDER BY id) ORDER BY id LIMIT 10 OFFSET 2';
        $one = $platform->parser($profile)->parse($sql)->find('oneselect')[0] ?? null;
        self::assertNotNull($one);
        $builder = new StatementAnalysisBuilder();
        SelectBinder::bindWindowOrderLimit($one, (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation), [], $builder, $sql);

        self::assertNotEmpty($builder->build()->columnReferences);
    }

    public function testBindSelectListExpandsStarsAndAliases(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('name', new TypeHint(TypeCategory::Text, 'TEXT'), Nullability::Nullable),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $sql = 'SELECT *, t.*, id AS user_id FROM t';
        $sel = $platform->parser($profile)->parse($sql)->find('selcollist')[0] ?? null;
        self::assertNotNull($sel);
        $shape = SelectBinder::bindSelectList($sel, (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation), new StatementAnalysisBuilder(), $sql);

        self::assertCount(5, $shape->fields);
    }

    public function testExpandUnqualifiedStarReportsErrorWithoutFrom(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'SELECT *';
        $sel = $platform->parser($profile)->parse($sql)->find('selcollist')[0] ?? null;
        self::assertNotNull($sel);
        $builder = new StatementAnalysisBuilder();
        $fields = [];
        $complete = true;
        SelectBinder::expandUnqualifiedStar($sel, new Scope(new Catalog([], ['main'], true, true, 'main')), $builder, $fields, $complete);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testExpandQualifiedStarReportsUnknownQualifier(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $sql = 'SELECT nope.* FROM t';
        $nm = $platform->parser($profile)->parse($sql)->find('nm')[0] ?? null;
        self::assertNotNull($nm);
        $builder = new StatementAnalysisBuilder();
        $fields = [];
        $complete = true;
        SelectBinder::expandQualifiedStar($nm, (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation), $builder, $fields, $complete);

        self::assertTrue($builder->build()->hasErrors());
    }

    public function testFlattenSelectListPreservesOrder(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sel = $platform->parser($profile)->parse('SELECT 1, 2, 3')->find('selcollist')[0] ?? null;
        self::assertNotNull($sel);
        self::assertCount(3, SelectBinder::flattenSelectList($sel));
    }

    public function testItemSpanCoversOnlyTheItemsOwnText(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'SELECT a, b AS n, t.* FROM t';
        $sel = $platform->parser($profile)->parse($sql)->find('selcollist')[0] ?? null;
        self::assertNotNull($sel);

        $spans = array_map(static fn ($item): string => SelectBinder::itemSpan($item)->slice($sql), SelectBinder::flattenSelectList($sel));

        self::assertSame(['a', 'b AS n', 't.*'], $spans);
    }

    public function testDefaultColumnNameUsesSliceOrIdentifier(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'SELECT t.id, 1 + 2 FROM t';
        $exprs = $platform->parser($profile)->parse($sql)->find('expr');
        self::assertSame('id', SelectBinder::defaultColumnName($exprs[0], $sql));
    }

    public function testLastBoundColumnAtMatchesSpan(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $decl = new TableDeclaration(new QualifiedName('main', 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $relation = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);
        $sql = 'SELECT id FROM t';
        $sel = $platform->parser($profile)->parse($sql)->find('selcollist')[0] ?? null;
        self::assertNotNull($sel);
        $expr = $sel->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        $builder = new StatementAnalysisBuilder();
        SelectBinder::bindSelectList($sel, (new Scope(new Catalog([$decl], ['main'], true, true, 'main')))->withRelation($relation), $builder, $sql);

        self::assertNotNull(SelectBinder::lastBoundColumnAt($builder, $expr));
    }

    public function testBindMultiValuesProducesRowShape(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = "VALUES (1, 'a'), (2, 'b')";
        $mvalues = $platform->parser($profile)->parse($sql)->find('mvalues')[0] ?? null;
        self::assertNotNull($mvalues);
        $shape = SelectBinder::bindMultiValues($mvalues, new Scope(new Catalog([], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertCount(2, $shape->fields);
    }

    public function testBindValuesProducesColumnNames(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = "VALUES (1, 'a')";
        $values = $platform->parser($profile)->parse($sql)->find('values')[0] ?? null;
        self::assertNotNull($values);
        $single = SelectBinder::bindValues($values, new Scope(new Catalog([], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertSame('column1', $single->fields[0]->name);
    }

    public function testBindCompoundTermMergesTheSelectItAddsWithTheOnesBefore(): void
    {
        $platform = Platform::shared();
        $sql = 'SELECT 1 UNION SELECT 2, 3';
        $node = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('selectnowith')[0] ?? null;
        self::assertNotNull($node);
        $builder = new StatementAnalysisBuilder();
        $left = new RowShape([new Field('1', new Span(7, 8), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true);

        $shape = SelectBinder::bindCompoundTerm($node, $left, new Scope(new Catalog([], ['main'], true, true, 'main')), $builder, $sql);

        self::assertSame('1', $shape->fields[0]->name);
        self::assertCount(1, $builder->diagnostics);
    }
}
