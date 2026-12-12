<?php

declare(strict_types=1);

namespace SqlSemantics\Diagnostic;

/**
 * Severity of a static semantic diagnostic.
 *
 * @visibility public
 * @example Checking severity values
 *     \SqlSemantics\Diagnostic\DiagnosticSeverity::Error->value // => 'error'
 */
enum DiagnosticSeverity: string
{
    case Error = 'error';
    case Warning = 'warning';
}
