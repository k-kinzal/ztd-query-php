<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Span;

/**
 * Structured span-anchored binding for a DML write statement or data-modifying CTE body.
 *
 * @visibility public
 * @example Reading the write kind of any write clause
 *     $kind = static fn (\SqlSemantics\Clause\WriteClause $clause): string => $clause->kind()->value;
 *     is_callable($kind) // => true
 */
interface WriteClause
{
    /**
     * Returns the source span covering this write clause.
     */
    public function span(): Span;

    /**
     * Returns the DML mutation kind performed by this clause.
     */
    public function kind(): WriteKind;

    /**
     * Returns the enclosing QueryScope identifier when bound inside a scope tree.
     */
    public function scopeId(): ?int;
}
