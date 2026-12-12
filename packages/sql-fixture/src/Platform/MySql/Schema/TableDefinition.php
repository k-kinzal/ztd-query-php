<?php

declare(strict_types=1);

namespace SqlFixture\Platform\MySql\Schema;

use SqlFixture\Schema\ColumnDefinition;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;

/**
 * Extracts table metadata from an analyzed CREATE TABLE statement.
 *
 * @visibility root
 */
final class TableDefinition
{
    /**
     * Reads the declared table identifier, without its database.
     */
    public function extractTableName(TableDeclaration $table): string
    {
        return $table->name->name;
    }

    /**
     * Reads the columns the statement defines, in the order it defines them.
     *
     * Columns a CREATE TABLE ... AS SELECT takes from its query have no definition and are not read.
     *
     * @return array<string, ColumnDefinition>
     * @throws \SqlFixture\Schema\Exception\MissingColumnDefinitionsException
     */
    public function extractColumns(Statement $statement, TableDeclaration $table): array
    {
        $columns = [];
        foreach ($table->columns as $column) {
            $type = $column->span === null ? null : $this->typeWithin($statement->tree(), $column->span);
            if ($type === null) {
                continue;
            }
            $columns[$column->name] = (new ColumnParser())->parseColumnDefinition($column, $type);
        }

        if ($columns === []) {
            throw new \SqlFixture\Schema\Exception\MissingColumnDefinitionsException($this->extractTableName($table));
        }

        return $columns;
    }

    /**
     * Finds the `type` node of the column definition covering the span.
     *
     * The type is the first `type` node of a column definition: it follows the column name,
     * before any expression of a DEFAULT, generated column or CHECK constraint.
     */
    public function typeWithin(Node $tree, Span $span): ?Node
    {
        foreach ($tree->find('type') as $type) {
            $range = $type->span();
            if ($range !== null && $range[0] >= $span->start && $range[1] <= $span->end) {
                return $type;
            }
        }
        return null;
    }

    /**
     * Reads the primary key columns, spelled as their columns are defined.
     *
     * @return list<string>
     */
    public function extractPrimaryKeys(TableDeclaration $table): array
    {
        $primaryKeys = [];
        foreach ($table->primaryKey as $key) {
            $spelling = $key;
            foreach ($table->columns as $column) {
                if (strcasecmp($column->name, $key) === 0) {
                    $spelling = $column->name;
                    break;
                }
            }
            $primaryKeys[] = $spelling;
        }
        return $primaryKeys;
    }
}
