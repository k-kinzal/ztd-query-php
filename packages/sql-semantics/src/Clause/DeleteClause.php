<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Span;

/**
 * Structured clause binding for a DELETE statement.
 *
 * @visibility public
 * @example Checking the write kind of a DELETE clause
 *     $ref = new \SqlSemantics\Binding\TableReference(new \SqlSemantics\Span(12, 17), new \SqlSemantics\QualifiedName(null, 'users'), null, \SqlSemantics\Binding\TableResolutionKind::Undeclared);
 *     (new \SqlSemantics\Clause\DeleteClause(new \SqlSemantics\Span(0, 25), [$ref]))->kind()->value // => 'delete'
 */
final class DeleteClause implements WriteClause
{
    /**
     * @param Span                 $span           Source span of the DELETE statement.
     * @param list<TableReference> $targets        Target table references deleted by this statement.
     * @param ?Span                $fromSpan       Optional USING clause span (PostgreSQL/MySQL) or joined FROM span (MySQL multi-table DELETE).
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
     * Returns the source span covering this DELETE clause.
     */
    public function span(): Span
    {
        return $this->span;
    }

    /**
     * Returns WriteKind::Delete.
     */
    public function kind(): WriteKind
    {
        return WriteKind::Delete;
    }

    /**
     * Returns the enclosing QueryScope identifier.
     */
    public function scopeId(): ?int
    {
        return $this->scopeId;
    }
}
