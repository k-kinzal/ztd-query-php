<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Schema\ReferentialAction;

#[CoversClass(ReferentialAction::class)]
#[Small]
final class ReferentialActionTest extends TestCase
{
    public function testCasesExposeReferentialActions(): void
    {
        self::assertSame('no_action', ReferentialAction::NoAction->value);
        self::assertSame('restrict', ReferentialAction::Restrict->value);
        self::assertSame('cascade', ReferentialAction::Cascade->value);
        self::assertSame('set_null', ReferentialAction::SetNull->value);
        self::assertSame('set_default', ReferentialAction::SetDefault->value);
    }
}
