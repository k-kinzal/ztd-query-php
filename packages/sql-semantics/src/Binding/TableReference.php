<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;

/**
 * A table reference in a query, write target, or DDL/object command, anchored to its exact source span.
 *
 * @visibility public
 * @example Reading the effective alias of a table reference
 *     (new \SqlSemantics\Binding\TableReference(new \SqlSemantics\Span(14, 19), new \SqlSemantics\QualifiedName(null, 'users'), 'u', \SqlSemantics\Binding\TableResolutionKind::Undeclared))->effectiveName() // => 'u'
 */
final class TableReference
{
    /**
     * Construct a table or relation reference anchored to a CST span.
     *
     * @param Span                $span        Byte range of the table reference in SQL.
     * @param QualifiedName       $name        Referenced relation name.
     * @param ?string             $alias       Optional exposed alias.
     * @param TableResolutionKind $resolution  Binding outcome for this reference.
     * @param ?TableDeclaration   $declaration Catalog declaration when resolved.
     * @param ?CteDefinition      $cte         CTE definition when bound to a WITH clause.
     * @param bool                $writeTarget Whether the reference is targeted by a DML write.
     * @param ?int                $scopeId     Identifier of the enclosing QueryScope.
     */
    public function __construct(
        public readonly Span $span,
        public readonly QualifiedName $name,
        public readonly ?string $alias,
        public readonly TableResolutionKind $resolution,
        public readonly ?TableDeclaration $declaration = null,
        public readonly ?CteDefinition $cte = null,
        public readonly bool $writeTarget = false,
        public readonly ?int $scopeId = null,
    ) {
    }

    /**
     * Returns the visible qualifier name in scope (the alias if given, otherwise the table name).
     */
    public function effectiveName(): string
    {
        return $this->alias ?? $this->name->name;
    }
}
