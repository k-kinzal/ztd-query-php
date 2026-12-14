<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Span;

#[CoversClass(Assignment::class)]
#[UsesClass(Span::class)]
#[Small]
final class AssignmentTest extends TestCase
{
    public function testExposesAssignmentSpansAndDefaultFlag(): void
    {
        $assignment = new Assignment('name', 'u', new Span(12, 18), new Span(21, 28), true, new Span(12, 28));

        self::assertSame('name', $assignment->column);
        self::assertSame('u', $assignment->qualifier);
        self::assertSame(12, $assignment->targetSpan->start);
        self::assertSame(21, $assignment->valueSpan->start);
        self::assertTrue($assignment->isDefault);
        self::assertSame(28, $assignment->span->end);
    }
}
