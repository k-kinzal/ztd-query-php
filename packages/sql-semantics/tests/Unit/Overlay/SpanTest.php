<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Span;

#[CoversClass(Span::class)]
#[Small]
final class SpanTest extends TestCase
{
    public function testLengthReturnsByteWidth(): void
    {
        self::assertSame(5, (new Span(7, 12))->length());
    }

    public function testContainsChecksInclusiveNesting(): void
    {
        $outer = new Span(0, 19);
        $inner = new Span(7, 12);

        self::assertTrue($outer->contains($inner));
        self::assertFalse($inner->contains($outer));
    }

    public function testEqualsComparesOffsets(): void
    {
        self::assertTrue((new Span(7, 12))->equals(new Span(7, 12)));
        self::assertFalse((new Span(7, 12))->equals(new Span(7, 13)));
    }

    public function testSliceExtractsSourceText(): void
    {
        self::assertSame('users', (new Span(7, 12))->slice('SELECT users FROM t'));
    }
}
