<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Contract;

use RuntimeException;
use SqlSemantics\Overlay\Diagnostic\Diagnostic;

/**
 * Raised by `Semantics::analyze()` when binding produces one or more semantic diagnostics.
 *
 * @visibility public
 * @example Reading the first diagnostic message
 *     (new \SqlSemantics\Platform\MySql\Contract\SemanticException([new \SqlSemantics\Overlay\Diagnostic\Diagnostic(\SqlSemantics\Overlay\Diagnostic\DiagnosticCode::UnknownTable, 'missing')]))->getMessage() // => 'missing'
 */
final class SemanticException extends RuntimeException implements \SqlSemantics\AnalysisException
{
    /**
     * @param non-empty-list<Diagnostic> $diagnostics
     */
    public function __construct(public readonly array $diagnostics)
    {
        parent::__construct($diagnostics[0]->message);
    }
}
