<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\VisibleRelation;

#[CoversClass(VisibleRelation::class)]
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
}
