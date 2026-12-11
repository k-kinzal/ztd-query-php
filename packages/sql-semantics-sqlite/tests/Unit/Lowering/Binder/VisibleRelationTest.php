<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;

#[CoversClass(VisibleRelation::class)]
final class VisibleRelationTest extends TestCase
{
    public function testAsNullableMarksRelationOuterJoined(): void
    {
        $rel = new VisibleRelation('u', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true), null, false);
        $nullable = $rel->asNullable();

        self::assertFalse($rel->nullable);
        self::assertTrue($nullable->nullable);
    }

    public function testShapeOfBuildsRowShapeFromTableDeclaration(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('main', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull)],
        );
        $shape = VisibleRelation::shapeOf($decl);

        self::assertTrue($shape->complete);
        self::assertCount(1, $shape->fields);
        self::assertSame('id', $shape->fields[0]->name);
    }

    public function testResolutionKindForClassifiesImplicitAndDeclared(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('main', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull)],
            true,
            null,
            ['rowid'],
        );
        $rel = new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl);

        self::assertSame(ColumnResolutionKind::Declared, $rel->resolutionKindFor('id'));
        self::assertSame(ColumnResolutionKind::Implicit, $rel->resolutionKindFor('rowid'));
    }
}
