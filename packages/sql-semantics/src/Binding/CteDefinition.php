<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

use SqlSemantics\Span;
use SqlSemantics\StatementKind;

/**
 * A Common Table Expression (`WITH [RECURSIVE] name [(cols)] AS (...)`) anchored to its source spans.
 *
 * @visibility public
 * @example Inspecting a CTE definition
 *     (new \SqlSemantics\Binding\CteDefinition(new \SqlSemantics\Span(5, 25), new \SqlSemantics\Span(15, 24), 'c', false, [], new \SqlSemantics\Binding\RowShape([], true)))->name // => 'c'
 */
final class CteDefinition
{
    /**
     * @param Span          $span          Byte span of the CTE item
     * @param Span          $bodySpan      Byte span of the CTE body query
     * @param string        $name          CTE name
     * @param bool          $recursive     Whether the enclosing WITH clause is RECURSIVE
     * @param list<string>  $columnAliases Explicit column aliases declared on the CTE header
     * @param RowShape      $shape         Exposed output row shape of the CTE
     * @param StatementKind $bodyKind      Statement kind of the CTE body (Select, or Insert/Update/Delete/Merge for data-modifying CTEs)
     * @param ?int          $scopeId       Identifier of the QueryScope created for this CTE body
     */
    public function __construct(
        public readonly Span $span,
        public readonly Span $bodySpan,
        public readonly string $name,
        public readonly bool $recursive,
        public readonly array $columnAliases,
        public readonly RowShape $shape,
        public readonly StatementKind $bodyKind = StatementKind::Select,
        public readonly ?int $scopeId = null,
    ) {
    }
}
