<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;

/**
 * A column reference in an expression or clause, anchored to its source span and resolved binding.
 *
 * @visibility public
 * @example Reading a column reference name
 *     (new \SqlSemantics\Overlay\Binding\ColumnReference(new \SqlSemantics\Overlay\Span(7, 11), 'u', 'id', \SqlSemantics\Overlay\Binding\ColumnResolutionKind::Undeclared, null, null, \SqlSemantics\Overlay\TypeHint::unknown(), \SqlSemantics\Overlay\Nullability::Unknown))->name // => 'id'
 */
final class ColumnReference
{
    /**
     * Construct a column reference bound to a CST span.
     *
     * @param Span                 $span        Byte range of the column reference in SQL.
     * @param ?string              $qualifier   Optional table or alias qualifier.
     * @param string               $name        Unquoted or folded column name.
     * @param ColumnResolutionKind $resolution  Binding outcome for the reference.
     * @param ?TableDeclaration    $table       Target table declaration when bound.
     * @param ?ColumnDeclaration   $column      Target column declaration when bound to catalog.
     * @param TypeHint             $type        Inferred type hint.
     * @param Nullability          $nullability Inferred nullability.
     */
    public function __construct(
        public readonly Span $span,
        public readonly ?string $qualifier,
        public readonly string $name,
        public readonly ColumnResolutionKind $resolution,
        public readonly ?TableDeclaration $table,
        public readonly ?ColumnDeclaration $column,
        public readonly TypeHint $type,
        public readonly Nullability $nullability,
    ) {
    }
}
