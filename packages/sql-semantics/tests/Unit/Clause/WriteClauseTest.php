<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Clause\WriteClause;
use SqlSemantics\Span;

#[CoversClass(WriteClause::class)]
#[UsesClass(Span::class)]
#[Small]
final class WriteClauseTest extends TestCase
{
    public function testSpanReturnsClauseSpan(): void
    {
        $span = new Span(0, 20);
        $clause = self::createStub(WriteClause::class);
        $clause->method('span')->willReturn($span);

        self::assertSame($span, $clause->span());
    }

    public function testKindReturnsWriteKind(): void
    {
        $clause = self::createStub(WriteClause::class);
        $clause->method('kind')->willReturn(WriteKind::Insert);

        self::assertSame(WriteKind::Insert, $clause->kind());
    }

    public function testScopeIdReturnsNullableScopeIdentifier(): void
    {
        $clause = self::createStub(WriteClause::class);
        $clause->method('scopeId')->willReturn(1);

        self::assertSame(1, $clause->scopeId());
    }
}
