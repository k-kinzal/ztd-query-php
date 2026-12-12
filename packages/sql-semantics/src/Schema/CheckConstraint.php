<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\Span;

/**
 * A CHECK constraint declared inline on a column or at table level.
 *
 * @visibility public
 * @example Reading a check constraint expression
 *     (new \SqlSemantics\Schema\CheckConstraint('chk_age', 'age >= 0', new \SqlSemantics\Span(20, 28)))->expression // => 'age >= 0'
 */
final class CheckConstraint
{
    /**
     * @param ?string $name           Optional constraint name.
     * @param string  $expression     Raw predicate SQL text inside CHECK (...).
     * @param Span    $expressionSpan Source span of the predicate expression.
     * @param ?Span   $span           Source span of the full CHECK constraint clause.
     * @param ?string $column         Column whose definition declares the constraint; null for a table constraint.
     * @param bool    $enforced       Whether the database refuses a row breaking it; false for MySQL `NOT ENFORCED`.
     */
    public function __construct(
        public readonly ?string $name,
        public readonly string $expression,
        public readonly Span $expressionSpan,
        public readonly ?Span $span = null,
        public readonly ?string $column = null,
        public readonly bool $enforced = true,
    ) {
    }
}
