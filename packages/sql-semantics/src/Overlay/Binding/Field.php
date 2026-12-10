<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Schema\ColumnDeclaration;
use SqlSemantics\Overlay\Schema\TableDeclaration;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;

/**
 * One output column in a query or RETURNING result shape.
 *
 * @visibility public
 * @example Inspecting an output field
 *     (new \SqlSemantics\Overlay\Binding\Field('id', new \SqlSemantics\Overlay\Span(7, 9), \SqlSemantics\Overlay\TypeHint::unknown(), \SqlSemantics\Overlay\Nullability::Unknown))->name // => 'id'
 */
final class Field
{
    /**
     * Construct a result column field.
     *
     * @param ?string            $name         Exposed result column name, or null when unnamed.
     * @param Span               $span         Byte range of the select item in SQL.
     * @param TypeHint           $type         Inferred type hint.
     * @param Nullability        $nullability  Inferred nullability.
     * @param ?TableDeclaration  $sourceTable  Origin table declaration when known.
     * @param ?ColumnDeclaration $sourceColumn Origin column declaration when known.
     * @param bool               $fromStar     Whether this field came from wildcard expansion.
     * @param ?string            $qualifier    Optional table/alias qualifier.
     */
    public function __construct(
        public readonly ?string $name,
        public readonly Span $span,
        public readonly TypeHint $type,
        public readonly Nullability $nullability,
        public readonly ?TableDeclaration $sourceTable = null,
        public readonly ?ColumnDeclaration $sourceColumn = null,
        public readonly bool $fromStar = false,
        public readonly ?string $qualifier = null,
    ) {
    }
}
