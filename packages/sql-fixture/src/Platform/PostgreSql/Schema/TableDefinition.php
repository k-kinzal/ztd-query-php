<?php

declare(strict_types=1);

namespace SqlFixture\Platform\PostgreSql\Schema;

use SqlFixture\Schema\ColumnDefinition;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\PostgreSql\Statement;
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
     * Columns a CREATE TABLE ... AS takes from its query, and those a CREATE TABLE ... OF or PARTITION OF takes
     * from another type or table, have no type written in the statement and are not read.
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
            $columns[$column->name] = (new ColumnParser())->parseColumnDefinition($statement->tree(), $column, $type);
        }

        if ($columns === []) {
            throw new \SqlFixture\Schema\Exception\MissingColumnDefinitionsException($this->extractTableName($table));
        }

        return $columns;
    }

    /**
     * Finds the `Typename` node of the column definition covering the span.
     *
     * The type follows the column name, before any expression of a DEFAULT, generated column or CHECK
     * constraint, so it is the `Typename` that starts first.
     */
    public function typeWithin(Node $tree, Span $span): ?Node
    {
        $found = null;
        $foundStart = null;
        foreach ($tree->find('Typename') as $type) {
            $range = $type->span();
            if ($range === null || $range[0] < $span->start || $range[1] > $span->end) {
                continue;
            }
            if ($foundStart === null || $range[0] < $foundStart) {
                $found = $type;
                $foundStart = $range[0];
            }
        }
        return $found;
    }

    /**
     * Reads the primary key columns, named as PostgreSQL folds them.
     *
     * @return list<string>
     */
    public function extractPrimaryKeys(TableDeclaration $table): array
    {
        return $table->primaryKey;
    }
}
