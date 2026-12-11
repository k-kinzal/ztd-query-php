<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use InvalidArgumentException;
use SqlSemantics\Nullability;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

/**
 * A column declared on a table or view.
 *
 * @visibility public
 * @example Declaring a primary key column
 *     (new \SqlSemantics\Schema\ColumnDeclaration('id', \SqlSemantics\TypeHint::fromDeclaredType('INTEGER'), \SqlSemantics\Nullability::NonNull, false, false, true))->primaryKey // => true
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
