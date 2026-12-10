<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Diagnostic;

use SqlSemantics\Overlay\Span;

/**
 * A static semantic error or warning anchored to an optional source span.
 *
 * @visibility public
 * @example Creating a diagnostic for an unknown column
 *     (new \SqlSemantics\Overlay\Diagnostic\Diagnostic(\SqlSemantics\Overlay\Diagnostic\DiagnosticCode::UnknownColumn, 'Unknown column x'))->code->value // => 'unknown_column'
 */
final class Diagnostic
{
    /**
     * Construct a semantic diagnostic anchored to an optional CST span.
     *
     * @param DiagnosticCode     $code     Machine-readable diagnostic code.
     * @param string             $message  Human-readable diagnostic message.
     * @param ?Span              $span     Optional byte range in SQL.
     * @param DiagnosticSeverity $severity Diagnostic severity level.
     */
    public function __construct(
        public readonly DiagnosticCode $code,
        public readonly string $message,
        public readonly ?Span $span = null,
        public readonly DiagnosticSeverity $severity = DiagnosticSeverity::Error,
    ) {
    }
}
