<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Nullability;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(ColumnReference::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class ColumnReferenceTest extends TestCase
{
    public function testExposesBindingMetadata(): void
    {
        $ref = new ColumnReference(new Span(7, 11), 'u', 'id', ColumnResolutionKind::Declared, null, null, TypeHint::unknown(), Nullability::NonNull);

        self::assertSame('u', $ref->qualifier);
        self::assertSame('id', $ref->name);
        self::assertSame(ColumnResolutionKind::Declared, $ref->resolution);
    }
}
