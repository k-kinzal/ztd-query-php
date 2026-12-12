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
     * @param string            $name                Declared column name.
     * @param TypeHint          $type                Declared or inferred column type.
     * @param Nullability       $nullability         Column nullability constraint.
     * @param bool              $hasDefault          Whether the column declares a DEFAULT clause.
     * @param bool              $generated           Whether the column is a generated column.
     * @param bool              $primaryKey          Whether the column is part of the table's primary key.
     * @param ?Span             $span                Source span of the column definition.
     * @param ?string           $defaultExpression   Raw SQL text of the DEFAULT expression when present.
     * @param ?Span             $defaultSpan         Source span of the DEFAULT expression when present.
     * @param bool              $autoIncrement       Whether the column is auto-incrementing or an identity column.
     * @param ?string           $generatedExpression Raw SQL text of the GENERATED ALWAYS AS (...) expression when present.
     * @param ?Span             $generatedSpan       Source span of the generated expression when present.
     * @param ?GeneratedStorage $generatedStorage    Storage mode (virtual or stored) for a generated column.
     * @param bool              $unique              Whether the column declares an inline UNIQUE constraint.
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
        public readonly ?string $defaultExpression = null,
        public readonly ?Span $defaultSpan = null,
        public readonly bool $autoIncrement = false,
        public readonly ?string $generatedExpression = null,
        public readonly ?Span $generatedSpan = null,
        public readonly ?GeneratedStorage $generatedStorage = null,
        public readonly bool $unique = false,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Column declaration must have a non-empty name.');
        }
    }
}
