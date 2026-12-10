<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Diagnostic\DiagnosticSeverity;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Platform\MySql\Contract\SemanticException;

#[CoversClass(SemanticException::class)]
final class SemanticExceptionTest extends TestCase
{
    public function testExceptionCarriesDiagnostics(): void
    {
        $diag = new Diagnostic(DiagnosticCode::UnknownColumn, 'unknown column', new Span(0, 4), DiagnosticSeverity::Error);
        $exception = new SemanticException([$diag]);

        self::assertSame([$diag], $exception->diagnostics);
        self::assertSame('unknown column', $exception->getMessage());
    }
}
