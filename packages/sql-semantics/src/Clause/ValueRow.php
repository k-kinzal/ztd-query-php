<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Span;

/**
 * A single parenthesized row tuple inside an INSERT ... VALUES clause.
 *
 * @visibility public
 * @example Reading the number of value expressions in a VALUES row
 *     count((new \SqlSemantics\Clause\ValueRow(new \SqlSemantics\Span(25, 34), [new \SqlSemantics\Span(26, 27), new \SqlSemantics\Span(29, 33)]))->valueSpans) // => 2
 */
final class ValueRow
{
    /**
     * @param Span       $span       Source span of the row tuple including parentheses.
     * @param list<Span> $valueSpans Source spans of each positional value expression (or DEFAULT) in order.
     */
    public function __construct(
        public readonly Span $span,
        public readonly array $valueSpans,
    ) {
    }
}
