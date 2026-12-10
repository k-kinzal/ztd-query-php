<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\WriteKind;

#[CoversClass(WriteKind::class)]
#[Small]
final class WriteKindTest extends TestCase
{
    public function testCasesExposeWriteOperations(): void
    {
        self::assertSame('insert', WriteKind::Insert->value);
        self::assertSame('replace', WriteKind::Replace->value);
        self::assertSame('merge', WriteKind::Merge->value);
    }
}
