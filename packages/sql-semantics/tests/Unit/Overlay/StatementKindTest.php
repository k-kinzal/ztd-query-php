<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\StatementKind;

#[CoversClass(StatementKind::class)]
#[Small]
final class StatementKindTest extends TestCase
{
    public function testCasesCoverQueryWriteDdlAndControl(): void
    {
        self::assertSame('select', StatementKind::Select->value);
        self::assertSame('merge', StatementKind::Merge->value);
        self::assertSame('admin', StatementKind::Admin->value);
    }
}
