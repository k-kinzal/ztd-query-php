<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;

/**
 * A table reference in a query, write target, or DDL/object command, anchored to its exact source span.
 *
 * @visibility public
 * @example Reading the effective alias of a table reference
 *     (new \SqlSemantics\Overlay\Binding\TableReference(new \SqlSemantics\Overlay\Span(14, 19), new \SqlSemantics\Overlay\QualifiedName(null, 'users'), 'u', \SqlSemantics\Overlay\Binding\TableResolutionKind::Undeclared))->effectiveName() // => 'u'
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
     */
    public function __construct(
        public readonly Span $span,
        public readonly QualifiedName $name,
        public readonly ?string $alias,
        public readonly TableResolutionKind $resolution,
        public readonly ?TableDeclaration $declaration = null,
        public readonly ?CteDefinition $cte = null,
        public readonly bool $writeTarget = false,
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
