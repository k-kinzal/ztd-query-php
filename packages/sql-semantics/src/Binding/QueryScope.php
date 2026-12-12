<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

use SqlSemantics\Span;

/**
 * A lexical scope node in a statement's hierarchical scope tree.
 *
 * Scopes are ordered with deterministic integer identifiers so table references,
 * column references, WITH clauses, and write clauses can be matched back to their
 * enclosing query boundary without traversing raw CST nodes.
 *
 * @visibility public
 * @example Inspecting a derived table scope
 *     (new \SqlSemantics\Binding\QueryScope(2, 1, \SqlSemantics\Binding\QueryScopeKind::DerivedTable, new \SqlSemantics\Span(15, 40), 'sub'))->label // => 'sub'
 */
final class QueryScope
{
    /**
     * @param int            $id       Unique positive scope identifier within the statement.
     * @param ?int           $parentId Enclosing scope identifier, or null for the root statement scope.
     * @param QueryScopeKind $kind     Syntactic role of this scope.
     * @param Span           $span     Source byte span covered by this scope.
     * @param ?string        $label    Optional CTE name or derived-table alias naming this scope.
     */
    public function __construct(
        public readonly int $id,
        public readonly ?int $parentId,
        public readonly QueryScopeKind $kind,
        public readonly Span $span,
        public readonly ?string $label = null,
    ) {
    }
}
