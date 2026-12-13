<?php

declare(strict_types=1);

namespace ZtdQuery\Schema;

/**
 * A CHECK constraint a table declares: a condition every row of the table must not make false.
 *
 * The expression is kept as the table declares it, in the dialect of the database, and is evaluated by that database
 * against the session's rows, so a value it reads means what the database makes of it. A row for which the condition
 * is unknown (NULL) satisfies it.
 *
 * @visibility public
 * @example Declare a check
 *     (new \ZtdQuery\Schema\CheckConstraint('stock_qty_check', 'qty >= 0'))->expression // => 'qty >= 0'
 */
final class CheckConstraint
{
    /**
     * @param string|null $name The name the database reports the constraint by, or null when it reports none
     * @param string $expression The condition, as the table declares it
     * @param bool $enforced Whether the database refuses a row that breaks it; false for MySQL's `NOT ENFORCED`
     */
    public function __construct(
        public readonly ?string $name,
        public readonly string $expression,
        public readonly bool $enforced = true,
    ) {
    }
}
