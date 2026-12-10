<?php

declare(strict_types=1);

namespace Tests\Unit\Overlay\Diagnostic;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Span;

#[CoversClass(Diagnostic::class)]
#[Small]
final class DiagnosticTest extends TestCase
{
    public function testExposesCodeMessageSpanAndSeverity(): void
    {
        $span = new Span(7, 8);
        $diag = new Diagnostic(DiagnosticCode::UnknownColumn, 'Unknown column x', $span, DiagnosticSeverity::Error);

        self::assertSame(DiagnosticCode::UnknownColumn, $diag->code);
        self::assertSame('Unknown column x', $diag->message);
        self::assertSame($span, $diag->span);
        self::assertSame(DiagnosticSeverity::Error, $diag->severity);
    }
}
