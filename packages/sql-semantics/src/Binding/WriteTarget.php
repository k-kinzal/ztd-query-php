<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

use SqlSemantics\Span;

/**
 * A table mutated by an INSERT, UPDATE, DELETE, REPLACE, or MERGE statement.
 *
 * @visibility public
 * @example Reading a write target kind
 *     $ref = new \SqlSemantics\Binding\TableReference(new \SqlSemantics\Span(12, 17), new \SqlSemantics\QualifiedName(null, 'users'), null, \SqlSemantics\Binding\TableResolutionKind::Undeclared, null, null, true);
 *     (new \SqlSemantics\Binding\WriteTarget(new \SqlSemantics\Span(0, 25), \SqlSemantics\Binding\WriteKind::Delete, $ref))->kind->value // => 'delete'
 */
final class WriteTarget
{
    /**
     * @param list<string> $targetColumns Explicit column names written by INSERT/UPDATE
     */
    public function __construct(
        public readonly Span $span,
        public readonly WriteKind $kind,
        public readonly TableReference $table,
        public readonly array $targetColumns = [],
        public readonly ?RowShape $returning = null,
    ) {
    }
}
