<?php

declare(strict_types=1);

namespace SqlFixture\Platform\MySql\Schema;

use SqlFixture\Schema\ColumnDefinition;
use SqlParser\Parser\Node;
use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;

/**
 * Translates a column the analysis declared into a fixture column definition.
 *
 * @visibility root
 */
final class ColumnParser
{
    /**
     * Combines the declared column with the type the server stores for it.
     */
    public function parseColumnDefinition(ColumnDeclaration $column, Node $type): ColumnDefinition
    {
        $shape = (new TypeParameters())->parse($type);
        $enumValues = in_array($shape->type, ['ENUM', 'SET'], true) ? $column->type->enumValues : null;

        return new ColumnDefinition(
            name: $column->name,
            type: $shape->type,
            length: $shape->length,
            precision: $shape->precision,
            scale: $shape->scale,
            nullable: $column->nullability !== Nullability::NonNull,
            unsigned: (new TypeParameters())->isUnsigned($type),
            default: (new DefaultExpression())->extractDefault($column->defaultExpression),
            autoIncrement: $column->autoIncrement,
            generated: $column->generated,
            enumValues: $enumValues,
        );
    }
}
