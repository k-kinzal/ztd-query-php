<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Diagnostic;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;

#[CoversClass(DiagnosticSeverity::class)]
#[Small]
final class DiagnosticSeverityTest extends TestCase
{
    public function testCasesExposeSeverities(): void
    {
        self::assertSame('error', DiagnosticSeverity::Error->value);
        self::assertSame('warning', DiagnosticSeverity::Warning->value);
    }
}
