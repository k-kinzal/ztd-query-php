<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\Sqlite\Contract\SemanticException;
use SqlSemantics\Span;

#[CoversClass(SemanticException::class)]
final class SemanticExceptionTest extends TestCase
{
    public function testDiagnosticsAreAttachedToException(): void
    {
        $diag = new Diagnostic(DiagnosticCode::UnknownTable, 'no such table', new Span(14, 15));
        $ex = new SemanticException([$diag]);

        self::assertSame('no such table', $ex->getMessage());
        self::assertCount(1, $ex->diagnostics);
        self::assertSame(DiagnosticCode::UnknownTable, $ex->diagnostics[0]->code);
    }
}
