<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;

#[CoversClass(UpdateConflictAction::class)]
final class UpdateConflictActionTest extends TestCase
{
    public function testDefinesEveryWayAnUpdateTreatsARowTheTableWouldRefuse(): void
    {
        self::assertSame(
            [UpdateConflictAction::Abort, UpdateConflictAction::Ignore, UpdateConflictAction::IgnoreDuplicates, UpdateConflictAction::Replace],
            UpdateConflictAction::cases(),
        );
    }
}
