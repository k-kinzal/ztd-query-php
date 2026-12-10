<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Diagnostic;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;

#[CoversClass(DiagnosticCode::class)]
#[Small]
final class DiagnosticCodeTest extends TestCase
{
    public function testCasesExposeMachineReadableCodes(): void
    {
        self::assertSame('unknown_table', DiagnosticCode::UnknownTable->value);
        self::assertSame('unknown_column', DiagnosticCode::UnknownColumn->value);
    }
}
