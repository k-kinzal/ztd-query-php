<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(Scope::class)]
final class ScopeTest extends TestCase
{
    public function testWithCteAndFindCte(): void
    {
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        $cte = new CteDefinition(new Span(0, 1), new Span(2, 5), 'c', false, [], new RowShape([], true));
        $next = $scope->withCte($cte);

        self::assertSame($cte, $next->findCte('C'));
        self::assertNull($next->findCte('other'));
    }

    public function testWithRelationAndHasLocalAlias(): void
    {
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        $rel = new VisibleRelation('users', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true));
        $next = $scope->withRelation($rel);

        self::assertTrue($next->hasLocalAlias('USERS'));
        self::assertFalse($next->hasLocalAlias('orders'));
    }

    public function testWithAllRelationsNullableMarksRelationsNullable(): void
    {
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true));
        $nullable = $scope->withRelation($rel)->withAllRelationsNullable();

        self::assertTrue($nullable->relations[0]->nullable);
    }

    public function testChildInheritsCtesAndTracksParent(): void
    {
        $cte = new CteDefinition(new Span(0, 1), new Span(2, 5), 'c', false, [], new RowShape([], true));
        $parent = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withCte($cte);
        $child = $parent->child();

        self::assertSame($parent, $child->parent);
        self::assertSame($cte, $child->findCte('c'));
    }

    public function testFindCteReturnsNullWhenAbsent(): void
    {
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        self::assertNull($scope->findCte('missing'));
    }

    public function testHasLocalAliasIsCaseInsensitive(): void
    {
        $scope = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withRelation(new VisibleRelation('Orders', new RowShape([], true)));
        self::assertTrue($scope->hasLocalAlias('orders'));
    }

    public function testFindQualifierResolvesLocalAndOuterScopes(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true));
        $parent = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withRelation($rel);
        $child = $parent->child();

        $local = $parent->findQualifier('u');
        $outer = $child->findQualifier('u');
        self::assertNotNull($local);
        self::assertFalse($local[1]);
        self::assertNotNull($outer);
        self::assertTrue($outer[1]);
    }

    public function testResolveUnqualifiedColumnFindsUniqueAndAmbiguousMatches(): void
    {
        $f = new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull);
        $s1 = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withRelation(new VisibleRelation('a', new RowShape([$f], true)));
        self::assertSame('unique', $s1->resolveUnqualifiedColumn('id')['status']);

        $s2 = $s1->withRelation(new VisibleRelation('b', new RowShape([$f], true)));
        self::assertSame('ambiguous', $s2->resolveUnqualifiedColumn('id')['status']);
    }

    public function testFindFieldInRelationMatchesExplicitAndImplicitColumns(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull)], true));
        self::assertNotNull(Scope::findFieldInRelation($rel, 'ID'));
        self::assertNull(Scope::findFieldInRelation($rel, 'missing'));
    }

    public function testWidenNullabilityConvertsNotNullToNullable(): void
    {
        $f = new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull);
        self::assertSame(Nullability::Nullable, Scope::widenNullability($f)->nullability);
    }

    public function testWithIdAssignsScopeIdentifier(): void
    {
        $scope = new Scope(new Catalog([], ['main'], true, false, 'main'));
        self::assertNull($scope->id);
        self::assertSame(3, $scope->withId(3)->id);
    }

    public function testDetachedDropsSiblingAndOuterRelations(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true));
        $parent = (new Scope(new Catalog([], ['main'], true, false, 'main')))->withRelation($rel);
        $detached = $parent->detached(2);

        self::assertSame(2, $detached->id);
        self::assertNull($detached->findQualifier('u'));
    }

    public function testHideColumnsFromHidesCoalescedRightSideColumns(): void
    {
        $f = new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull);
        $scope = (new Scope(new Catalog([], ['main'], true, false, 'main')))
            ->withRelation(new VisibleRelation('a', new RowShape([$f], true)))
            ->withRelation(new VisibleRelation('b', new RowShape([$f], true)))
            ->hideColumnsFrom(1, ['id']);

        self::assertSame('unique', $scope->resolveUnqualifiedColumn('id')['status']);
    }
}
