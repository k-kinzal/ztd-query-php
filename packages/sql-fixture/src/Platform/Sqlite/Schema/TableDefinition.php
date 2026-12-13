<?php

declare(strict_types=1);

namespace SqlFixture\Platform\Sqlite\Schema;

use SqlFixture\Schema\ColumnDefinition;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Statement;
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
     * Reads the declared table name, without its schema.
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
            $definition = $column->span === null ? null : $this->definitionWithin($statement->tree(), $column->span);
            if ($definition === null) {
                continue;
            }
            $columns[$column->name] = (new ColumnParser())->parseColumnDefinition($statement->tree(), $column, $definition);
        }

        if ($columns === []) {
            throw new \SqlFixture\Schema\Exception\MissingColumnDefinitionsException($this->extractTableName($table));
        }

        return $columns;
    }

    /**
     * Finds the `columnname` node, the name and type of a column definition, covering the span.
     */
    public function definitionWithin(Node $tree, Span $span): ?Node
    {
        foreach ($tree->find('columnname') as $definition) {
            $range = $definition->span();
            if ($range !== null && $range[0] >= $span->start && $range[1] <= $span->end) {
                return $definition;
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
