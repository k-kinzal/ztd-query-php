<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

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
