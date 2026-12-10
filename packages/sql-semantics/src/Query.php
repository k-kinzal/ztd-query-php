<?php

declare(strict_types=1);

namespace SqlSemantics;

use SqlSemantics\Overlay\Overlay;

/**
 * A checked result of analyzing SQL.
 *
 * The lossless SQL text is preserved verbatim from the CST via {@see toString()},
 * and all semantic bindings, declarations, result shapes, write targets,
 * parameters, and diagnostics are exposed through {@see Overlay()}.
 *
 * @visibility public
 * @example Retrieving SQL and overlay metadata from any database query result
 *     $query = new class implements \SqlSemantics\Query {
 *         public function toString(): string { return 'SELECT 1'; }
 *         public function overlay(): \SqlSemantics\Overlay\Overlay { return new \SqlSemantics\Overlay\Overlay(\SqlSemantics\Overlay\StatementKind::Select, new \SqlSemantics\Overlay\Span(0, 8)); }
 *     };
 *     [$query->toString(), $query->overlay()->kind->value] // => ['SELECT 1', 'select']
 */
interface Query
{
    /**
     * Returns the lossless SQL text of the analyzed CST.
     */
    public function toString(): string;

    /**
     * Returns the CST-anchored semantic overlay derived against the analysis context.
     */
    public function overlay(): Overlay;
}
