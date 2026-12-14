<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\ValueRow;
use SqlSemantics\Span;

#[CoversClass(ValueRow::class)]
#[UsesClass(Span::class)]
#[Small]
final class ValueRowTest extends TestCase
{
    public function testExposesTupleAndElementSpans(): void
    {
        $row = new ValueRow(new Span(20, 30), [new Span(21, 22), new Span(24, 29)]);

        self::assertSame(20, $row->span->start);
        self::assertCount(2, $row->valueSpans);
    }
}
