<?php

declare(strict_types=1);

namespace SqlFixture\Platform\Sqlite\Schema;

use SqlFixture\Schema\ColumnDefinition;
use SqlParser\Parser\Node;
use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;

/**
 * Translates a column the analysis declared into a fixture column definition.
 *
 * A column SQLite fills with the rowid when a row leaves it out, an INTEGER PRIMARY KEY, is an auto-increment
 * column, whether or not AUTOINCREMENT is written.
 *
 * @visibility root
 */
final class ColumnParser
{
    /**
     * Combines the declared column with the type written for it.
     */
    public function parseColumnDefinition(Node $tree, ColumnDeclaration $column, Node $definition): ColumnDefinition
    {
        $shape = (new TypeDeclaration())->parse($definition, $column->type);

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
