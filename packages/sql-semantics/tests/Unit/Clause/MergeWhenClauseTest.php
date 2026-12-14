<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\MergeActionKind;
use SqlSemantics\Clause\MergeWhenClause;
use SqlSemantics\Span;

#[CoversClass(MergeWhenClause::class)]
#[UsesClass(Span::class)]
#[Small]
final class MergeWhenClauseTest extends TestCase
{
    public function testExposesBranchDetails(): void
    {
        $when = new MergeWhenClause(
            new Span(40, 80),
            false,
            new Span(56, 64),
            MergeActionKind::Insert,
            ['id', 'name'],
            [new Span(72, 74), new Span(76, 79)],
        );

        self::assertFalse($when->matched);
        self::assertSame(MergeActionKind::Insert, $when->action);
        self::assertSame(['id', 'name'], $when->targetColumns);
        self::assertCount(2, $when->valueSpans);
    }
}
