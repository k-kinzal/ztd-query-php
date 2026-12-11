<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

use SqlSemantics\Span;

/**
 * A single WHEN [NOT] MATCHED branch inside a MERGE statement.
 *
 * @visibility public
 * @example Inspecting a MERGE WHEN MATCHED DELETE branch
 *     (new \SqlSemantics\Clause\MergeWhenClause(new \SqlSemantics\Span(40, 65), true, null, \SqlSemantics\Clause\MergeActionKind::Delete))->matched // => true
 */
final class MergeWhenClause
{
    /**
     * @param Span             $span          Source span of the WHEN branch.
     * @param bool             $matched       True for WHEN MATCHED, false for WHEN NOT MATCHED [BY SOURCE|TARGET].
     * @param ?Span            $conditionSpan Optional additional AND predicate span.
     * @param MergeActionKind  $action        Action performed when this branch matches.
     * @param list<string>     $targetColumns Explicit target column names for INSERT actions.
     * @param list<Span>       $valueSpans    Positional value expression spans for INSERT VALUES actions.
     * @param list<Assignment> $assignments   SET assignments for UPDATE actions.
     */
    public function __construct(
        public readonly Span $span,
        public readonly bool $matched,
        public readonly ?Span $conditionSpan,
        public readonly MergeActionKind $action,
        public readonly array $targetColumns = [],
        public readonly array $valueSpans = [],
        public readonly array $assignments = [],
    ) {
    }
}
