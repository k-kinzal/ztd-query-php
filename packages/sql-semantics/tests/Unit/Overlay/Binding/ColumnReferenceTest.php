<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;

#[CoversClass(ColumnReference::class)]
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
