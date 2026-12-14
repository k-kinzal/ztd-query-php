<?php

declare(strict_types=1);

namespace Tests\Unit\Diagnostic;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Span;

#[CoversClass(Diagnostic::class)]
#[UsesClass(Span::class)]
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
