<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeHint;

#[CoversClass(VisibleRelation::class)]
#[UsesClass(Scope::class)]
final class VisibleRelationTest extends TestCase
{
    public function testAsNullableMarksRelationAndFieldsNullable(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 't'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $rel = (new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl))->asNullable();

        self::assertTrue($rel->nullable);
        self::assertSame(Nullability::Nullable, $rel->shape->fields[0]->nullability);
    }

    public function testShapeOfBuildsCompleteShapeForTableDeclaration(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 't'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
        );
        $shape = VisibleRelation::shapeOf($decl);

        self::assertTrue($shape->complete);
        self::assertCount(1, $shape->fields);
        self::assertSame('id', $shape->fields[0]->name);
    }

    public function testResolutionKindForDistinguishesImplicitAndDeclared(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('public', 't'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::unknown(), Nullability::NonNull, primaryKey: true)],
            implicitColumns: ['ctid'],
        );
        $rel = new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl);

        self::assertSame(ColumnResolutionKind::Declared, $rel->resolutionKindFor('id'));
        self::assertSame(ColumnResolutionKind::Implicit, $rel->resolutionKindFor('ctid'));
    }

    public function testWithHiddenColumnsTracksHiddenNames(): void
    {
        $rel = new VisibleRelation('t', new RowShape([], true));
        $hidden = $rel->withHiddenColumns(['id']);

        self::assertTrue($hidden->isHiddenColumn('id'));
        self::assertFalse($hidden->isHiddenColumn('name'));
    }

    public function testIsHiddenColumnMatchesExactIdentifier(): void
    {
        $rel = new VisibleRelation('t', new RowShape([], true), null, false, null, ['id' => true]);

        self::assertTrue($rel->isHiddenColumn('id'));
        self::assertFalse($rel->isHiddenColumn('ID'));
    }
}
