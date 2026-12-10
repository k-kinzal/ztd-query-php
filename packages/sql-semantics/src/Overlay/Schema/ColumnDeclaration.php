<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Schema;

use InvalidArgumentException;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;

/**
 * A column declared on a table or view.
 *
 * @visibility public
 * @example Declaring a primary key column
 *     (new \SqlSemantics\Overlay\Schema\ColumnDeclaration('id', \SqlSemantics\Overlay\TypeHint::fromDeclaredType('INTEGER'), \SqlSemantics\Overlay\Nullability::NonNull, false, false, true))->primaryKey // => true
 */
final class ColumnDeclaration
{
    /**
     * @throws InvalidArgumentException When the column name is empty
     */
    public function __construct(
        public readonly string $name,
        public readonly TypeHint $type,
        public readonly Nullability $nullability = Nullability::Nullable,
        public readonly bool $hasDefault = false,
        public readonly bool $generated = false,
        public readonly bool $primaryKey = false,
        public readonly ?Span $span = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Column declaration must have a non-empty name.');
        }
    }
}
