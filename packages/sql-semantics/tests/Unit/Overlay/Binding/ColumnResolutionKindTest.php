<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;

#[CoversClass(ColumnResolutionKind::class)]
#[Small]
final class ColumnResolutionKindTest extends TestCase
{
    public function testCasesExposeColumnBindingStates(): void
    {
        self::assertSame('declared', ColumnResolutionKind::Declared->value);
        self::assertSame('missing', ColumnResolutionKind::Missing->value);
    }
}
