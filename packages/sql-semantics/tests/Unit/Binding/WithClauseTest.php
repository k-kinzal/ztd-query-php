<?php

declare(strict_types=1);

namespace Tests\Unit\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Span;

#[CoversClass(WithClause::class)]
#[UsesClass(CteDefinition::class)]
#[UsesClass(RowShape::class)]
#[UsesClass(Span::class)]
#[Small]
final class WithClauseTest extends TestCase
{
    public function testExposesRecursiveFlagAndCtes(): void
    {
        $cte = new CteDefinition(new Span(15, 35), new Span(22, 34), 'c', true, ['id'], new RowShape([], true));
        $with = new WithClause(new Span(0, 35), true, [$cte], 1);

        self::assertSame(0, $with->span->start);
        self::assertTrue($with->recursive);
        self::assertCount(1, $with->ctes);
        self::assertSame(1, $with->scopeId);
    }
}
