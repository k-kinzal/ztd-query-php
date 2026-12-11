<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\Span;

/**
 * A UNIQUE constraint declared inline on a column or over multiple columns at table level.
 *
 * @visibility public
 * @example Inspecting unique constraint columns
 *     (new \SqlSemantics\Schema\UniqueConstraint('uq_users_email', ['email']))->columns // => ['email']
 */
final class UniqueConstraint
{
    /**
     * @param ?string      $name    Optional constraint name.
     * @param list<string> $columns Constrained column names in declaration order.
     * @param ?Span        $span    Source span of the constraint clause.
     */
    public function __construct(
        public readonly ?string $name,
        public readonly array $columns,
        public readonly ?Span $span = null,
    ) {
    }
}
