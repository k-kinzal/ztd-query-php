<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\TableResolutionKind;

#[CoversClass(TableResolutionKind::class)]
#[Small]
final class TableResolutionKindTest extends TestCase
{
    public function testCasesExposeTableResolutionStates(): void
    {
        self::assertSame('declared', TableResolutionKind::Declared->value);
        self::assertSame('common_table', TableResolutionKind::CommonTable->value);
    }
}
