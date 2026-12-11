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
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;

#[CoversClass(VisibleRelation::class)]
final class VisibleRelationTest extends TestCase
{
    public function testAsNullableMarksRelationNullable(): void
    {
        $decl = new TableDeclaration(new QualifiedName('(current)', 'users'), RelationKind::BaseTable, []);
        $rel = new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl);

        self::assertTrue($rel->asNullable()->nullable);
    }

    public function testHidingUnqualifiedRecordsHiddenColumns(): void
    {
        $decl = new TableDeclaration(new QualifiedName('(current)', 'users'), RelationKind::BaseTable, []);
        $rel = (new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl))->hidingUnqualified(['id' => true]);

        self::assertArrayHasKey('id', $rel->hiddenUnqualified);
    }

    public function testShapeOfBuildsRowShapeFromTableDeclaration(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('(current)', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true)],
        );

        $shape = VisibleRelation::shapeOf($decl);
        self::assertCount(1, $shape->fields);
        self::assertSame('id', $shape->fields[0]->name);
    }

    public function testResolutionKindForDistinguishesDeclaredAndDerived(): void
    {
        $decl = new TableDeclaration(
            new QualifiedName('(current)', 'users'),
            RelationKind::BaseTable,
            [new ColumnDeclaration('id', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true)],
        );
        $declared = new VisibleRelation('u', VisibleRelation::shapeOf($decl), null, false, $decl);
        $derived = new VisibleRelation('d', VisibleRelation::shapeOf($decl));

        self::assertSame(ColumnResolutionKind::Declared, $declared->resolutionKindFor('id'));
        self::assertSame(ColumnResolutionKind::Derived, $derived->resolutionKindFor('id'));
    }
}
