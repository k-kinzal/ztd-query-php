<?php

declare(strict_types=1);

namespace Tests\Unit\Clause;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\MergeActionKind;

#[CoversClass(MergeActionKind::class)]
#[Small]
final class MergeActionKindTest extends TestCase
{
    public function testCasesExposeMergeActions(): void
    {
        self::assertSame('insert', MergeActionKind::Insert->value);
        self::assertSame('update', MergeActionKind::Update->value);
        self::assertSame('delete', MergeActionKind::Delete->value);
        self::assertSame('do_nothing', MergeActionKind::DoNothing->value);
    }
}
