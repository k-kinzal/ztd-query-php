<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;

#[CoversClass(Field::class)]
#[Small]
final class FieldTest extends TestCase
{
    public function testExposesFieldProperties(): void
    {
        $field = new Field('id', new Span(7, 9), TypeHint::fromDeclaredType('INT'), Nullability::NonNull, null, null, true);

        self::assertSame('id', $field->name);
        self::assertTrue($field->fromStar);
    }
}
