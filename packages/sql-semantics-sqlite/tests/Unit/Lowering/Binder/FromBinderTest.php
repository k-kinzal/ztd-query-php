<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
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

#[CoversClass(FromBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(SelectBinder::class)]
final class FromBinderTest extends TestCase
{
    public function testBindFromAndBindSelTabListResolveJoinedTables(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $a = new TableDeclaration(new QualifiedName('main', 'a'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $b = new TableDeclaration(new QualifiedName('main', 'b'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'SELECT a.id FROM a LEFT JOIN b ON a.id = b.id';
        $from = $platform->parser($profile)->parse($sql)->find('from')[0] ?? null;
        self::assertNotNull($from);
        $scope = FromBinder::bindFrom($from, new Scope(new Catalog([$a, $b], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertCount(2, $scope->relations);
        self::assertTrue($scope->relations[1]->nullable);
    }

    public function testBindSelTabListHandlesSubqueryAndUsing(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $a = new TableDeclaration(new QualifiedName('main', 'a'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $b = new TableDeclaration(new QualifiedName('main', 'b'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'SELECT * FROM (SELECT id FROM a) sub JOIN b USING (id)';
        $list = $platform->parser($profile)->parse($sql)->find('seltablist')[0] ?? null;
        self::assertNotNull($list);
        $scope = FromBinder::bindSelTabList($list, new Scope(new Catalog([$a, $b], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql);

        self::assertCount(2, $scope->relations);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerJoinTypes(): iterable
    {
        yield 'left' => ['SELECT * FROM a LEFT JOIN b ON a.id = b.id', 'LEFT'];
        yield 'right' => ['SELECT * FROM a RIGHT JOIN b ON a.id = b.id', 'RIGHT'];
        yield 'full' => ['SELECT * FROM a FULL JOIN b ON a.id = b.id', 'FULL'];
        yield 'inner' => ['SELECT * FROM a INNER JOIN b ON a.id = b.id', 'INNER'];
    }

    #[DataProvider('providerJoinTypes')]
    public function testClassifyJoinDistinguishesLeftRightFullInner(string $sql, string $expected): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $joinOp = $platform->parser($profile)->parse($sql)->find('joinop')[0] ?? null;
        self::assertNotNull($joinOp);
        self::assertSame($expected, FromBinder::classifyJoin($joinOp));
    }

    public function testIsNaturalJoinDetectsNaturalKeyword(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $natOp = $platform->parser($profile)->parse('SELECT * FROM a NATURAL JOIN b')->find('joinop')[0] ?? null;
        $innerOp = $platform->parser($profile)->parse('SELECT * FROM a INNER JOIN b ON a.id = b.id')->find('joinop')[0] ?? null;

        self::assertNotNull($natOp);
        self::assertNotNull($innerOp);
        self::assertTrue(FromBinder::isNaturalJoin($natOp));
        self::assertFalse(FromBinder::isNaturalJoin($innerOp));
    }

    public function testSharedColumnsFindsOverlappingNames(): void
    {
        $id = new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull);
        $x = new Field('x', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull);
        $left = [new VisibleRelation('a', new RowShape([$id, $x], true))];
        $right = [new VisibleRelation('b', new RowShape([$id], true))];

        self::assertSame(['id'], FromBinder::sharedColumns($left, $right));
    }

    public function testBindTabItemHandlesNamedTableAndSubquery(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $a = new TableDeclaration(new QualifiedName('main', 'a'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $sql = 'SELECT * FROM a AS x';
        $list = $platform->parser($profile)->parse($sql)->find('seltablist')[0] ?? null;
        self::assertNotNull($list);
        $next = FromBinder::bindTabItem($list, new Scope(new Catalog([$a], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), $sql, false);

        self::assertCount(1, $next->relations);
        self::assertSame('x', $next->relations[0]->alias);
    }

    public function testBindNamedTableResolvesTableRelation(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $a = new TableDeclaration(new QualifiedName('main', 'a'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $list = $platform->parser($profile)->parse('SELECT * FROM a')->find('seltablist')[0] ?? null;
        self::assertNotNull($list);
        $next = FromBinder::bindNamedTable($list, 'a_alias', new Scope(new Catalog([$a], ['main'], true, true, 'main')), new StatementAnalysisBuilder(), false);

        self::assertCount(1, $next->relations);
        self::assertSame('a_alias', $next->relations[0]->alias);
    }

    public function testResolveRelationDetectsMissingAndOpenTables(): void
    {
        $builder = new StatementAnalysisBuilder();
        $rel = FromBinder::resolveRelation(new QualifiedName(null, 'missing'), null, new Span(0, 7), new Scope(new Catalog([], ['main'], true, true, 'main')), $builder, false);
        self::assertFalse($rel->shape->complete);
        self::assertTrue($builder->build()->hasErrors());
    }

    public function testBindOnUsingBindsOnPredicateAndUsingColumns(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'SELECT * FROM a JOIN b USING (id)';
        $onUsings = $platform->parser($profile)->parse($sql)->find('on_using');
        $using = $onUsings[1] ?? null;
        self::assertNotNull($using);
        $field = new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull);
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))
            ->withRelation(new VisibleRelation('a', new RowShape([$field], true)))
            ->withRelation(new VisibleRelation('b', new RowShape([$field], true)));
        $builder = new StatementAnalysisBuilder();
        FromBinder::bindOnUsing($using, $scope, $builder, $sql);
        self::assertCount(1, $builder->build()->columnReferences);
    }

    public function testCollectIdListExtractsColumnNameNodes(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $idList = $platform->parser($profile)->parse('SELECT * FROM a JOIN b USING (id)')->find('idlist')[0] ?? null;
        self::assertNotNull($idList);
        self::assertCount(1, FromBinder::collectIdList($idList));
    }

    public function testFindUsingFieldFindsFieldAcrossRelations(): void
    {
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation(new VisibleRelation('a', new RowShape([
            new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull),
        ], true)));
        self::assertNotNull(FromBinder::findUsingField('id', $scope));
        self::assertNull(FromBinder::findUsingField('missing', $scope));
    }

    public function testAllRelationsCompleteChecksCompleteness(): void
    {
        $base = new Scope(new Catalog([], ['main'], true, true, 'main'));
        $complete = $base->withRelation(new VisibleRelation('a', new RowShape([], true)));
        $incomplete = $base->withRelation(new VisibleRelation('b', new RowShape([], false)));
        self::assertTrue(FromBinder::allRelationsComplete($complete));
        self::assertFalse(FromBinder::allRelationsComplete($incomplete));
    }

    public function testBindJoinedTableJoinsTheTableItAddsAsItsJoinSays(): void
    {
        $platform = Platform::shared();
        $a = new TableDeclaration(new QualifiedName('main', 'a'), RelationKind::BaseTable, [new ColumnDeclaration('id', TypeHint::unknown())]);
        $b = new TableDeclaration(new QualifiedName('main', 'b'), RelationKind::BaseTable, [new ColumnDeclaration('id', TypeHint::unknown())]);
        $sql = 'SELECT * FROM a LEFT JOIN b ON 1';
        $lists = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('seltablist');
        self::assertCount(2, $lists);
        $builder = new StatementAnalysisBuilder();
        $scope = FromBinder::bindJoinedTable($lists[1], new Scope(new Catalog([$a, $b], ['main'], true, true, 'main')), $builder, $sql);
        $scope = FromBinder::bindJoinedTable($lists[0], $scope, $builder, $sql);

        self::assertSame(['a', 'b'], array_map(static fn (VisibleRelation $r): string => $r->alias, $scope->relations));
        self::assertSame([false, true], array_map(static fn (VisibleRelation $r): bool => $r->nullable, $scope->relations));
    }
}
