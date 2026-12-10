<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Overlay;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Query;

#[CoversClass(Query::class)]
#[Small]
final class QueryTest extends TestCase
{
    public function testToStringIsAvailableOnTheContract(): void
    {
        $overlay = new Overlay(StatementKind::Select, new Span(0, 8));
        $value = new class ($overlay) implements Query {
            public function __construct(private readonly Overlay $overlay)
            {
            }

            public function toString(): string
            {
                return 'SELECT 1';
            }

            public function overlay(): Overlay
            {
                return $this->overlay;
            }
        };

        self::assertSame('SELECT 1', $value->toString());
    }

    public function testOverlayReturnsTheSemanticOverlay(): void
    {
        $overlay = new Overlay(StatementKind::Select, new Span(0, 8));
        $value = new class ($overlay) implements Query {
            public function __construct(private readonly Overlay $overlay)
            {
            }

            public function toString(): string
            {
                return 'SELECT 1';
            }

            public function overlay(): Overlay
            {
                return $this->overlay;
            }
        };

        self::assertSame($overlay, $value->overlay());
    }
}
