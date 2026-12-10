<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\Span;

/**
 * A Common Table Expression (`WITH [RECURSIVE] name [(cols)] AS (...)`) anchored to its source spans.
 *
 * @visibility public
 * @example Inspecting a CTE definition
 *     (new \SqlSemantics\Overlay\Binding\CteDefinition(new \SqlSemantics\Overlay\Span(5, 25), new \SqlSemantics\Overlay\Span(15, 24), 'c', false, [], new \SqlSemantics\Overlay\Binding\RowShape([], true)))->name // => 'c'
 */
final class CteDefinition
{
    /**
     * @param Span $span Byte span of the CTE item
     * @param Span $bodySpan Byte span of the CTE body query
     * @param list<string> $columnAliases Explicit column aliases declared on the CTE header
     */
    public function __construct(
        public readonly Span $span,
        public readonly Span $bodySpan,
        public readonly string $name,
        public readonly bool $recursive,
        public readonly array $columnAliases,
        public readonly RowShape $shape,
    ) {
    }
}
