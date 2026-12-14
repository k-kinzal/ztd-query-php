<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(TypeMapper::class)]
final class ScopeTest extends TestCase
{
    public function testWithCteAndFindCte(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $cte = new CteDefinition(new Span(0, 5), new Span(6, 10), 'c', false, [], new RowShape([], true));
        $next = $scope->withCte($cte);

        self::assertSame($cte, $next->findCte('c'));
        self::assertNull($next->findCte('C'));
    }

    public function testFindCteReturnsNullWhenMissing(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        self::assertNull($scope->findCte('nope'));
    }

    public function testWithRelationAndHasLocalAlias(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $rel = new VisibleRelation('u', new RowShape([], true));
        $next = $scope->withRelation($rel);

        self::assertTrue($next->hasLocalAlias('u'));
        self::assertFalse($next->hasLocalAlias('x'));
    }

    public function testHasLocalAliasChecksOnlyCurrentScope(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $parent = $scope->withRelation(new VisibleRelation('u', new RowShape([], true)));

        self::assertFalse($parent->child()->hasLocalAlias('u'));
    }

    public function testWithAllRelationsNullableWidensFields(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $shape = new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true);
        $next = $scope->withRelation(new VisibleRelation('u', $shape))->withAllRelationsNullable();

        self::assertSame(Nullability::Nullable, $next->relations[0]->shape->fields[0]->nullability);
    }

    public function testChildInheritsCtesAndOuterRelations(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $cte = new CteDefinition(new Span(0, 5), new Span(6, 10), 'c', false, [], new RowShape([], true));
        $rel = new VisibleRelation('u', new RowShape([], true));
        $child = $scope->withCte($cte)->withRelation($rel)->child();

        self::assertSame($cte, $child->findCte('c'));
        self::assertNotNull($child->findQualifier('u'));
    }

    public function testFindQualifierDistinguishesLocalAndOuter(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $rel = new VisibleRelation('u', new RowShape([], true));
        $parent = $scope->withRelation($rel);

        $local = $parent->findQualifier('u');
        self::assertNotNull($local);
        self::assertFalse($local[1]);

        $outer = $parent->child()->findQualifier('u');
        self::assertNotNull($outer);
        self::assertTrue($outer[1]);
    }

    public function testResolveUnqualifiedColumnFindsColumn(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $shape = new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true);
        $next = $scope->withRelation(new VisibleRelation('u', $shape));

        $result = $next->resolveUnqualifiedColumn('id');
        self::assertSame('unique', $result['status']);
        self::assertSame('id', $result['field']?->name);
    }

    public function testFindFieldInRelationFindsDeclaredAndImplicitSystemColumn(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 't'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
            implicitColumns: ['ctid'],
        );
        $rel = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);

        self::assertNotNull(Scope::findFieldInRelation($rel, 'id'));
        self::assertNotNull(Scope::findFieldInRelation($rel, 'ctid'));
        self::assertNull(Scope::findFieldInRelation($rel, 'missing'));
    }

    public function testWidenNullabilityMakesNonNullNullable(): void
    {
        $field = new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::NonNull);

        self::assertSame(Nullability::Nullable, Scope::widenNullability($field)->nullability);
    }

    public function testWithScopeIdSetsScopeId(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));

        self::assertNull($scope->scopeId);
        self::assertSame(3, $scope->withScopeId(3)->scopeId);
    }

    public function testWithoutSiblingsHidesCurrentFromRelationsButKeepsParent(): void
    {
        $catalog = new Catalog([], ['pg_temp', 'public'], false, true, 'public');
        $outer = (new Scope($catalog))->withRelation(new VisibleRelation('o', new RowShape([], true)));
        $inner = $outer->child()->withRelation(new VisibleRelation('s', new RowShape([], true)));
        $isolated = $inner->withoutSiblings(4);

        self::assertSame(4, $isolated->scopeId);
        self::assertNull($isolated->findQualifier('s'));
        self::assertNotNull($isolated->findQualifier('o'));
    }

    public function testInSchemaMatchesOnlyUnaliasedTablesOfTheSchema(): void
    {
        $scope = new Scope(new Catalog([], ['pg_temp', 'public'], false, true, 'public'));
        $declared = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, [], true);
        $plain = new VisibleRelation('users', new RowShape([], true), new TableReference(new Span(0, 5), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, $declared));
        $aliased = new VisibleRelation('u', new RowShape([], true), new TableReference(new Span(0, 7), new QualifiedName(null, 'users'), 'u', TableResolutionKind::Declared, $declared));
        $unknown = new VisibleRelation('t', new RowShape([], false), new TableReference(new Span(0, 1), new QualifiedName(null, 't'), null, TableResolutionKind::Undeclared));
        $cte = new VisibleRelation('c', new RowShape([], false), new TableReference(new Span(0, 1), new QualifiedName(null, 'c'), null, TableResolutionKind::CommonTable));

        self::assertTrue($scope->inSchema($plain, 'public'));
        self::assertFalse($scope->inSchema($plain, 'other'));
        self::assertFalse($scope->inSchema($aliased, 'public'));
        self::assertTrue($scope->inSchema($unknown, 'other'));
        self::assertFalse($scope->inSchema($cte, 'public'));
        self::assertFalse($scope->inSchema(new VisibleRelation('d', new RowShape([], false)), 'public'));
    }
}
