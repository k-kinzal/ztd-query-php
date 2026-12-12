<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\WriteKind;
use SqlSemantics\Span;

/**
 * Structured clause binding for an INSERT or REPLACE statement.
 *
 * @visibility public
 * @example Checking the write kind of an INSERT clause
 *     $ref = new \SqlSemantics\Binding\TableReference(new \SqlSemantics\Span(12, 17), new \SqlSemantics\QualifiedName(null, 'users'), null, \SqlSemantics\Binding\TableResolutionKind::Undeclared);
 *     (new \SqlSemantics\Clause\InsertClause(new \SqlSemantics\Span(0, 35), false, false, $ref, ['id'], \SqlSemantics\Clause\InsertSourceKind::Values))->kind()->value // => 'insert'
 */
final class InsertClause implements WriteClause
{
    /**
     * @param Span             $span           Source span of the INSERT/REPLACE statement.
     * @param bool             $isReplace      True for REPLACE INTO / INSERT OR REPLACE.
     * @param bool             $ignore         True for INSERT IGNORE / INSERT OR IGNORE.
     * @param TableReference   $target         Target table reference.
     * @param list<string>     $targetColumns  Explicit target column names in order (empty when omitted).
     * @param InsertSourceKind $sourceKind     Whether rows come from VALUES, SELECT, DEFAULT VALUES, or SET.
     * @param list<ValueRow>   $valueRows      Row tuples when sourceKind is Values.
     * @param ?Span            $querySpan      Source query span when sourceKind is Query.
     * @param list<Assignment> $assignments    SET assignments when sourceKind is Assignments (MySQL INSERT ... SET).
     * @param ?UpsertClause    $upsert         Optional ON CONFLICT / ON DUPLICATE KEY UPDATE clause.
     * @param ?Span            $returningSpan  Optional RETURNING projection span.
     * @param ?RowShape        $returningShape Optional output shape of the RETURNING clause.
     * @param ?int             $scopeId        Identifier of the enclosing QueryScope.
     */
    public function __construct(
        public readonly Span $span,
        public readonly bool $isReplace,
        public readonly bool $ignore,
        public readonly TableReference $target,
        public readonly array $targetColumns,
        public readonly InsertSourceKind $sourceKind,
        public readonly array $valueRows = [],
        public readonly ?Span $querySpan = null,
        public readonly array $assignments = [],
        public readonly ?UpsertClause $upsert = null,
        public readonly ?Span $returningSpan = null,
        public readonly ?RowShape $returningShape = null,
        public readonly ?int $scopeId = null,
    ) {
    }

    /**
     * Returns the source span covering this INSERT/REPLACE clause.
     */
    public function span(): Span
    {
        return $this->span;
    }

    /**
     * Returns WriteKind::Replace for REPLACE statements and WriteKind::Insert otherwise.
     */
    public function kind(): WriteKind
    {
        return $this->isReplace ? WriteKind::Replace : WriteKind::Insert;
    }

    /**
     * Returns the enclosing QueryScope identifier.
     */
    public function scopeId(): ?int
    {
        return $this->scopeId;
    }
}
