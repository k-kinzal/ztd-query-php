<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Span;

/**
 * An ON CONFLICT (SQLite/PostgreSQL) or ON DUPLICATE KEY UPDATE (MySQL) upsert clause.
 *
 * @visibility public
 * @example Inspecting an ON CONFLICT DO NOTHING clause
 *     (new \SqlSemantics\Clause\UpsertClause(new \SqlSemantics\Span(40, 62), \SqlSemantics\Clause\UpsertAction::DoNothing, ['id']))->conflictColumns // => ['id']
 */
final class UpsertClause
{
    /**
     * @param Span             $span               Source span of the full upsert clause.
     * @param UpsertAction     $action             Whether conflicts are ignored or resolved by update.
     * @param list<string>     $conflictColumns    Indexed column names listed in ON CONFLICT (...).
     * @param ?string          $conflictConstraint Named constraint targeted by ON CONFLICT ON CONSTRAINT name.
     * @param ?Span            $conflictWhereSpan  Optional index predicate span in ON CONFLICT (...) WHERE ...
     * @param list<Assignment> $assignments        SET assignments executed on conflict update.
     * @param ?Span            $whereSpan          Optional DO UPDATE SET ... WHERE predicate span.
     * @param ?string          $rowAlias           Alias naming the incoming row in the update (MySQL `VALUES (...) AS new`), or null.
     * @param list<string>     $rowAliasColumns    Column aliases declared after the row alias (`AS new (a, b)`), in order.
     */
    public function __construct(
        public readonly Span $span,
        public readonly UpsertAction $action,
        public readonly array $conflictColumns = [],
        public readonly ?string $conflictConstraint = null,
        public readonly ?Span $conflictWhereSpan = null,
        public readonly array $assignments = [],
        public readonly ?Span $whereSpan = null,
        public readonly ?string $rowAlias = null,
        public readonly array $rowAliasColumns = [],
    ) {
    }
}
