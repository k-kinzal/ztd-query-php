<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Contract;

use SqlSemantics\Diagnostic\Diagnostic;

/**
 * Raised by `Semantics::analyze()` when the statement analysis contains one or more error diagnostics.
 *
 * @visibility public
 * @example Reading the first diagnostic message
 *     $diag = new \SqlSemantics\Diagnostic\Diagnostic(\SqlSemantics\Diagnostic\DiagnosticCode::UnknownTable, 'unknown table: x');
 *     (new \SqlSemantics\Platform\PostgreSql\Contract\SemanticException([$diag]))->getMessage() // => 'unknown table: x'
 */
final class SemanticException extends AnalysisException
{
    /**
     * Creates a semantic exception carrying all diagnostics collected during analysis.
     *
     * @param non-empty-list<Diagnostic> $diagnostics
     */
    public function __construct(
        public readonly array $diagnostics,
    ) {
        parent::__construct($diagnostics[0]->message);
    }
}
