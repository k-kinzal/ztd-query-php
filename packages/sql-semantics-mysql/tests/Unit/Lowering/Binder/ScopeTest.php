<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(Scope::class)]
final class ScopeTest extends TestCase
{
    public function testWithCteRegistersCteImmutably(): void
    {
        $cte = new CteDefinition(new Span(0, 10), new Span(4, 10), 'c', false, [], new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true));
        $empty = new Scope(new Catalog([], ['(current)'], true, true, '(current)'));
        $updated = $empty->withCte($cte);

        self::assertNull($empty->findCte('c'));
        self::assertSame($cte, $updated->findCte('c'));
    }

    public function testWithRelationRegistersRelationImmutably(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true));
        $empty = new Scope(new Catalog([], ['(current)'], true, true, '(current)'));
        $updated = $empty->withRelation($rel);

        self::assertFalse($empty->hasLocalAlias('u'));
        self::assertTrue($updated->hasLocalAlias('u'));
    }

    public function testWithAllRelationsNullableMarksRelationsNullable(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true));
        $scope = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withRelation($rel)->withAllRelationsNullable();

        self::assertTrue($scope->relations[0]->nullable);
    }

    public function testWithScopeIdUpdatesScopeIdentifierImmutably(): void
    {
        $empty = new Scope(new Catalog([], ['(current)'], true, true, '(current)'));
        $scoped = $empty->withScopeId(3);

        self::assertNull($empty->scopeId);
        self::assertSame(3, $scoped->scopeId);
    }

    public function testChildLinksParentScope(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true));
        $child = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withRelation($rel)->child();

        self::assertFalse($child->hasLocalAlias('u'));
        self::assertNotNull($child->findQualifier('u'));
    }

    public function testFindCteIsCaseInsensitive(): void
    {
        $cte = new CteDefinition(new Span(0, 10), new Span(4, 10), 'ActiveUsers', false, [], new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true));
        $scope = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withCte($cte);

        self::assertSame($cte, $scope->findCte('activeusers'));
        self::assertNull($scope->findCte('missing'));
    }

    public function testHasLocalAliasChecksCurrentScopeOnly(): void
    {
        $rel = new VisibleRelation('Users', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true));
        $scope = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withRelation($rel);

        self::assertTrue($scope->hasLocalAlias('Users'));
        self::assertFalse($scope->hasLocalAlias('users'));
    }

    public function testFindQualifierDistinguishesLocalAndOuter(): void
    {
        $rel = new VisibleRelation('Users', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::Unknown)], true));
        $scope = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withRelation($rel);

        self::assertSame([$rel, false], $scope->findQualifier('Users'));
        self::assertSame([$rel, true], $scope->child()->findQualifier('Users'));
        self::assertNull($scope->findQualifier('other'));
    }

    public function testResolveUnqualifiedColumnFallsBackToOuterScope(): void
    {
        $field = new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull);
        $rel = new VisibleRelation('u', new RowShape([$field], true));
        $child = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withRelation($rel)->child();

        $resolved = $child->resolveUnqualifiedColumn('id');
        self::assertSame('unique', $resolved['status']);
        self::assertTrue($resolved['outer']);
    }

    public function testFindFieldInRelationMatchesCaseInsensitively(): void
    {
        $field = new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull);
        $rel = new VisibleRelation('u', new RowShape([$field], true));

        self::assertSame($field, Scope::findFieldInRelation($rel, 'ID'));
        self::assertNull(Scope::findFieldInRelation($rel, 'missing'));
    }

    public function testWidenNullabilityPromotesNotNullToNullable(): void
    {
        $field = new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull);

        self::assertSame(Nullability::Nullable, Scope::widenNullability($field)->nullability);
    }

    public function testWithoutSiblingsHidesSiblingRelationsWhilePreservingOuterParent(): void
    {
        $outerField = new Field('outer_id', new Span(0, 8), TypeHint::unknown(), Nullability::NonNull);
        $siblingField = new Field('sib_id', new Span(0, 6), TypeHint::unknown(), Nullability::NonNull);
        $outer = (new Scope(new Catalog([], ['(current)'], true, true, '(current)')))->withRelation(new VisibleRelation('o', new RowShape([$outerField], true)));
        $withSibling = $outer->child()->withRelation(new VisibleRelation('s', new RowShape([$siblingField], true)));
        $derived = $withSibling->withoutSiblings(99);

        self::assertSame(99, $derived->scopeId);
        self::assertNull($derived->findQualifier('s'));
        self::assertNotNull($derived->findQualifier('o'));
    }
}
