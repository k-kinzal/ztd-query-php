<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\Span;

/**
 * A table mutated by an INSERT, UPDATE, DELETE, REPLACE, or MERGE statement.
 *
 * @visibility public
 * @example Reading a write target kind
 *     $ref = new \SqlSemantics\Overlay\Binding\TableReference(new \SqlSemantics\Overlay\Span(12, 17), new \SqlSemantics\Overlay\QualifiedName(null, 'users'), null, \SqlSemantics\Overlay\Binding\TableResolutionKind::Undeclared, null, null, true);
 *     (new \SqlSemantics\Overlay\Binding\WriteTarget(new \SqlSemantics\Overlay\Span(0, 25), \SqlSemantics\Overlay\Binding\WriteKind::Delete, $ref))->kind->value // => 'delete'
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
