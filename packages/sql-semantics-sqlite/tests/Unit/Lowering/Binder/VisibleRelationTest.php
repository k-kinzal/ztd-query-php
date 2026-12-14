<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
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

    public function testWithHiddenColumnsTracksCoalescedColumns(): void
    {
        $rel = new VisibleRelation('b', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true));
        $hidden = $rel->withHiddenColumns(['ID']);

        self::assertSame([], $rel->hiddenColumns);
        self::assertSame(['id'], $hidden->hiddenColumns);
    }

    public function testIsHiddenColumnChecksCaseInsensitively(): void
    {
        $rel = (new VisibleRelation('b', new RowShape([new Field('id', new Span(0, 2), TypeHint::unknown(), Nullability::NonNull)], true)))->withHiddenColumns(['ID']);

        self::assertTrue($rel->isHiddenColumn('id'));
        self::assertFalse($rel->isHiddenColumn('other'));
    }
}
