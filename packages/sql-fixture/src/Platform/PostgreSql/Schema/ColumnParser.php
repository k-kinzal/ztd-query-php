<?php

declare(strict_types=1);

namespace SqlFixture\Platform\PostgreSql\Schema;

use SqlFixture\Schema\ColumnDefinition;
use SqlParser\Parser\Node;
use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;

/**
 * Translates a column the analysis declared into a fixture column definition.
 *
 * A serial column and an identity column are filled by PostgreSQL, so both are auto-increment columns. An identity
 * column and a stored generated column are generated: a row cannot name them with a value of its own.
 *
 * @visibility root
 */
final class ColumnParser
{
    /**
     * Combines the declared column with the type written for it.
     */
    public function parseColumnDefinition(Node $tree, ColumnDeclaration $column, Node $typename): ColumnDefinition
    {
        $shape = (new TypeDeclaration())->parse($typename, $column->type);

        return new ColumnDefinition(
            name: $column->name,
            type: $shape->type,
            length: $shape->length,
            precision: $shape->precision,
            scale: $shape->scale,
            nullable: $column->nullability !== Nullability::NonNull,
            unsigned: false,
            default: (new DefaultExpression())->extractDefault($tree, $column),
            autoIncrement: $column->autoIncrement,
            generated: $column->generated,
            enumValues: null,
        );
    }
}
