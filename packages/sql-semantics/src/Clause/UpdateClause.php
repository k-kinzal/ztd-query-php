<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Span;

/**
 * Structured clause binding for an UPDATE statement.
 *
 * @visibility public
 * @example Checking the write kind of an UPDATE clause
 *     $ref = new \SqlSemantics\Binding\TableReference(new \SqlSemantics\Span(7, 12), new \SqlSemantics\QualifiedName(null, 'users'), null, \SqlSemantics\Binding\TableResolutionKind::Undeclared);
 *     (new \SqlSemantics\Clause\UpdateClause(new \SqlSemantics\Span(0, 30), [$ref], []))->kind()->value // => 'update'
 */
final class UpdateClause implements WriteClause
{
    /**
     * @param Span                 $span           Source span of the UPDATE statement.
     * @param list<TableReference> $targets        Target table references (multiple for MySQL multi-table UPDATE).
     * @param list<Assignment>     $assignments    SET clause column assignments in order.
     * @param ?Span                $fromSpan       Optional FROM clause span (SQLite/PostgreSQL UPDATE ... FROM) or joined target-list span.
     * @param ?Span                $whereSpan      Optional WHERE predicate span.
     * @param ?Span                $orderBySpan    Optional ORDER BY clause span (SQLite/MySQL).
     * @param ?Span                $limitSpan      Optional LIMIT clause span (SQLite/MySQL).
     * @param ?Span                $returningSpan  Optional RETURNING projection span.
     * @param ?RowShape            $returningShape Optional output shape of the RETURNING clause.
     * @param ?int                 $scopeId        Identifier of the enclosing QueryScope.
     */
    public function __construct(
        public readonly Span $span,
        public readonly array $targets,
        public readonly array $assignments,
        public readonly ?Span $fromSpan = null,
        public readonly ?Span $whereSpan = null,
        public readonly ?Span $orderBySpan = null,
        public readonly ?Span $limitSpan = null,
        public readonly ?Span $returningSpan = null,
        public readonly ?RowShape $returningShape = null,
        public readonly ?int $scopeId = null,
    ) {
    }

    /**
     * Returns the source span covering this UPDATE clause.
     */
    public function span(): Span
    {
        return $this->span;
    }

    /**
     * Returns WriteKind::Update.
     */
    public function kind(): WriteKind
    {
        return WriteKind::Update;
    }

    /**
     * Returns the enclosing QueryScope identifier.
     */
    public function scopeId(): ?int
    {
        return $this->scopeId;
    }
}
