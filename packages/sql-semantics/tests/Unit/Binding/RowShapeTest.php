<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(RowShape::class)]
#[UsesClass(Field::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class RowShapeTest extends TestCase
{
    public function testCountReturnsFieldCount(): void
    {
        $shape = new RowShape([new Field('id', new Span(7, 9), TypeHint::unknown(), Nullability::Unknown)], false);

        self::assertSame(1, $shape->count());
    }

    public function testFieldLooksUpByIndexOrUniqueName(): void
    {
        $f1 = new Field('id', new Span(7, 9), TypeHint::unknown(), Nullability::Unknown);
        $f2 = new Field('name', new Span(11, 15), TypeHint::unknown(), Nullability::Unknown);
        $shape = new RowShape([$f1, $f2], false);

        self::assertSame($f1, $shape->field(0));
        self::assertSame($f2, $shape->field('NAME'));
        self::assertNull($shape->field(5));
        self::assertNull($shape->field('missing'));
    }

    public function testMatchingReturnsAllMatchingFields(): void
    {
        $f1 = new Field('id', new Span(7, 9), TypeHint::unknown(), Nullability::Unknown);
        $f2 = new Field('ID', new Span(11, 13), TypeHint::unknown(), Nullability::Unknown);
        $shape = new RowShape([$f1, $f2], true);

        self::assertSame([$f1, $f2], $shape->matching('id'));
        self::assertNull($shape->field('id'));
    }
}
