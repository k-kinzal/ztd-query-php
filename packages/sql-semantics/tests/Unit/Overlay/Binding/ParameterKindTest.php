<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Binding;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Binding\ParameterKind;

#[CoversClass(ParameterKind::class)]
#[Small]
final class ParameterKindTest extends TestCase
{
    public function testCasesExposePlaceholderForms(): void
    {
        self::assertSame('positional', ParameterKind::Positional->value);
        self::assertSame('numbered', ParameterKind::Numbered->value);
        self::assertSame('named', ParameterKind::Named->value);
    }
}
