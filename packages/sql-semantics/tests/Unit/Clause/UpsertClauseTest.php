<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Clause\UpsertClause;
use SqlSemantics\Span;

#[CoversClass(UpsertClause::class)]
#[UsesClass(Span::class)]
#[UsesClass(Assignment::class)]
#[Small]
final class UpsertClauseTest extends TestCase
{
    public function testExposesConflictTargetAndAssignments(): void
    {
        $assignment = new Assignment('name', null, new Span(60, 64), new Span(67, 80), false, new Span(60, 80));
        $upsert = new UpsertClause(
            new Span(35, 95),
            UpsertAction::DoUpdate,
            ['id'],
            null,
            new Span(50, 58),
            [$assignment],
            new Span(85, 95),
        );

        self::assertSame(UpsertAction::DoUpdate, $upsert->action);
        self::assertSame(['id'], $upsert->conflictColumns);
        self::assertNull($upsert->conflictConstraint);
        self::assertSame(50, $upsert->conflictWhereSpan?->start);
        self::assertCount(1, $upsert->assignments);
        self::assertSame(85, $upsert->whereSpan?->start);
    }

    public function testHasNoRowAliasByDefault(): void
    {
        $upsert = new UpsertClause(new Span(35, 95), UpsertAction::DoUpdate);

        self::assertNull($upsert->rowAlias);
        self::assertSame([], $upsert->rowAliasColumns);
    }

    public function testExposesRowAliasAndItsColumnAliases(): void
    {
        $upsert = new UpsertClause(new Span(35, 95), UpsertAction::DoUpdate, [], null, null, [], null, 'new', ['a', 'b']);

        self::assertSame('new', $upsert->rowAlias);
        self::assertSame(['a', 'b'], $upsert->rowAliasColumns);
    }
}
