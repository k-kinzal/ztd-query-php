<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Span;

#[CoversClass(CheckConstraint::class)]
#[UsesClass(Span::class)]
#[Small]
final class CheckConstraintTest extends TestCase
{
    public function testExposesPredicateExpressionAndSpans(): void
    {
        $chk = new CheckConstraint('chk_amount', 'amount >= 0', new Span(20, 31), new Span(10, 32));

        self::assertSame('chk_amount', $chk->name);
        self::assertSame('amount >= 0', $chk->expression);
        self::assertSame(20, $chk->expressionSpan->start);
        self::assertSame(10, $chk->span?->start);
        self::assertNull($chk->column);
    }

    public function testRecordsTheColumnDeclaringIt(): void
    {
        self::assertSame('amount', (new CheckConstraint(null, 'amount >= 0', new Span(20, 31), null, 'amount'))->column);
    }
}
