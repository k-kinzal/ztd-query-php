<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

use SqlSemantics\Span;

/**
 * A WITH [RECURSIVE] clause grouping one or more CTE definitions at a specific source span.
 *
 * @visibility public
 * @example Inspecting a WITH clause
 *     (new \SqlSemantics\Binding\WithClause(new \SqlSemantics\Span(0, 30), true, []))->recursive // => true
 */
final class WithClause
{
    /**
     * @param Span                $span      Byte span of the full WITH [RECURSIVE] ... clause.
     * @param bool                $recursive Whether the WITH clause specifies RECURSIVE.
     * @param list<CteDefinition> $ctes      Ordered CTE items declared by this WITH clause.
     * @param ?int                $scopeId   Identifier of the enclosing QueryScope.
     */
    public function __construct(
        public readonly Span $span,
        public readonly bool $recursive,
        public readonly array $ctes,
        public readonly ?int $scopeId = null,
    ) {
    }
}
