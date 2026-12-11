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
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(FromBinder::class)]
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
        $scope = FromBinder::bindFrom($from, new Scope(new Catalog([$a, $b], ['main'], true, true, 'main')), new OverlayBuilder(), $sql);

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
        $scope = FromBinder::bindSelTabList($list, new Scope(new Catalog([$a, $b], ['main'], true, true, 'main')), new OverlayBuilder(), $sql);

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
        $next = FromBinder::bindTabItem($list, new Scope(new Catalog([$a], ['main'], true, true, 'main')), new OverlayBuilder(), $sql, false);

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
        $next = FromBinder::bindNamedTable($list, 'a_alias', new Scope(new Catalog([$a], ['main'], true, true, 'main')), new OverlayBuilder(), false);

        self::assertCount(1, $next->relations);
        self::assertSame('a_alias', $next->relations[0]->alias);
    }

    public function testResolveRelationDetectsMissingAndOpenTables(): void
    {
        $builder = new OverlayBuilder();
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
        $builder = new OverlayBuilder();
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
}
