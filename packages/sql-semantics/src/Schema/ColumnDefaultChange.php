<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\Span;

/**
 * A change of the default of one column by `ALTER TABLE` (MySQL `ALTER [COLUMN] c SET DEFAULT ...` or `DROP DEFAULT`).
 *
 * @visibility public
 * @example Dropping the default of a column
 *     (new \SqlSemantics\Schema\ColumnDefaultChange('value', null, null))->expression // => null
 */
final class ColumnDefaultChange
{
    /**
     * @param string  $column         Name of the column whose default changes.
     * @param ?string $expression     SQL text of the new default, as `ColumnDeclaration::$defaultExpression` records it, or null when the default is dropped.
     * @param ?Span   $expressionSpan Source span of the new default, or null when the default is dropped.
     */
    public function __construct(
        public readonly string $column,
        public readonly ?string $expression,
        public readonly ?Span $expressionSpan,
    ) {
    }

    /**
     * Returns the column with this default, or without a default when it is dropped.
     *
     * An auto-incrementing column still supplies a value of its own without a default.
     */
    public function applyTo(ColumnDeclaration $column): ColumnDeclaration
    {
        return new ColumnDeclaration(
            $column->name,
            $column->type,
            $column->nullability,
            $this->expression !== null || $column->autoIncrement,
            $column->generated,
            $column->primaryKey,
            $column->span,
            $this->expression,
            $this->expressionSpan,
            $column->autoIncrement,
            $column->generatedExpression,
            $column->generatedSpan,
            $column->generatedStorage,
            $column->unique,
        );
    }
}
