<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Contract\SemanticException;

#[CoversClass(SemanticException::class)]
final class SemanticExceptionTest extends TestCase
{
    public function testExposesDiagnosticsAndFirstMessage(): void
    {
        $diag = new Diagnostic(DiagnosticCode::UnknownTable, 'unknown table: t');
        $ex = new SemanticException([$diag]);

        self::assertSame('unknown table: t', $ex->getMessage());
        self::assertSame([$diag], $ex->diagnostics);
    }
}
