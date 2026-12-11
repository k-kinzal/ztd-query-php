<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\UpsertAction;

#[CoversClass(UpsertAction::class)]
#[Small]
final class UpsertActionTest extends TestCase
{
    public function testCasesExposeUpsertActions(): void
    {
        self::assertSame('do_nothing', UpsertAction::DoNothing->value);
        self::assertSame('do_update', UpsertAction::DoUpdate->value);
    }
}
