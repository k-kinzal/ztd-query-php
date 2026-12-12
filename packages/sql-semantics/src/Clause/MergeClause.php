<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Span;

/**
 * Structured clause binding for a MERGE statement.
 *
 * @visibility public
 * @example Checking the write kind of a MERGE clause
 *     $target = new \SqlSemantics\Binding\TableReference(new \SqlSemantics\Span(11, 16), new \SqlSemantics\QualifiedName(null, 'users'), 't', \SqlSemantics\Binding\TableResolutionKind::Undeclared);
 *     (new \SqlSemantics\Clause\MergeClause(new \SqlSemantics\Span(0, 80), $target, new \SqlSemantics\Span(23, 30), null, new \SqlSemantics\Span(34, 48), []))->kind()->value // => 'merge'
 */
final class MergeClause implements WriteClause
{
    /**
     * @param Span                  $span           Source span of the MERGE statement.
     * @param TableReference        $target         Target table reference.
     * @param Span                  $sourceSpan     Source span of the USING source relation or subquery.
     * @param ?TableReference       $sourceTable    Source table reference when USING targets a direct relation.
     * @param Span                  $onSpan         Source span of the ON join predicate.
     * @param list<MergeWhenClause> $whenClauses    Ordered WHEN [NOT] MATCHED clauses.
     * @param ?Span                 $returningSpan  Optional RETURNING projection span.
     * @param ?RowShape             $returningShape Optional output shape of the RETURNING clause.
     * @param ?int                  $scopeId        Identifier of the enclosing QueryScope.
     */
    public function __construct(
        public readonly Span $span,
        public readonly TableReference $target,
        public readonly Span $sourceSpan,
        public readonly ?TableReference $sourceTable,
        public readonly Span $onSpan,
        public readonly array $whenClauses,
        public readonly ?Span $returningSpan = null,
        public readonly ?RowShape $returningShape = null,
        public readonly ?int $scopeId = null,
    ) {
    }

    /**
     * Returns the source span covering this MERGE clause.
     */
    public function span(): Span
    {
        return $this->span;
    }

    /**
     * Returns WriteKind::Merge.
     */
    public function kind(): WriteKind
    {
        return WriteKind::Merge;
    }

    /**
     * Returns the enclosing QueryScope identifier.
     */
    public function scopeId(): ?int
    {
        return $this->scopeId;
    }
}
