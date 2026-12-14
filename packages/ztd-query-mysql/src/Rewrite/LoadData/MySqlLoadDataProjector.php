<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\LoadData;

use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlValueRenderer;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Turns LOAD DATA LOCAL into the INSERT of the rows its file holds.
 *
 * The file is read on the client, as `LOAD DATA LOCAL` reads it; each line becomes a row, its fields assigned to the
 * listed columns or user variables, and each SET expression evaluated with the line's user variables in place.
 * Duplicate rows are replaced with REPLACE and skipped otherwise, as MySQL reads LOCAL input with IGNORE. A LOAD DATA
 * without LOCAL reads a file on the server, which a rewrite cannot read, and is refused before its table is looked up.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class MySqlLoadDataProjector
{
    private MySqlIdentifierQuoter $quoter;

    private MySqlValueRenderer $valueRenderer;

    /**
     * Binds the registry of the tables a file can be loaded into.
     */
    public function __construct(private readonly TableDefinitionRegistry $registry, private readonly TokenDecoder $decoder = new TokenDecoder())
    {
        $this->quoter = new MySqlIdentifierQuoter();
        $this->valueRenderer = new MySqlValueRenderer();
    }

    /**
     * Returns the REPLACE or INSERT IGNORE of the rows a LOAD DATA LOCAL statement loads.
     *
     * @throws UnsupportedSqlException When the statement cannot be simulated, as a LOAD DATA without LOCAL cannot.
     * @throws UnknownSchemaException When the table does not exist.
     */
    public function project(Statement $statement, string $sql): string
    {
        $load = new LoadDataStatement($statement, $this->decoder, $sql);
        $load->assertSimulated();
        $table = $load->table();
        $definition = $this->registry->get($table) ?? throw new UnknownSchemaException($sql, $table, 'table');
        $targets = $this->targets($load->targets(), $definition, $sql);
        $assignments = $this->assignments($load, $definition, $sql);
        $columns = $this->columns($targets, $assignments, $definition);
        if ($columns === []) {
            throw new UnsupportedSqlException($sql, 'LOAD DATA has no target columns');
        }
        $format = $load->format();
        $source = SourceText::of($statement);
        $rows = [];
        foreach (array_slice((new RecordParser())->splitRecords((new InputFile())->read($load->file(), $sql), $format), $load->ignoredLines()) as $record) {
            if ($format->linePrefix !== '' && !str_starts_with($record, $format->linePrefix)) {
                continue;
            }
            $values = (new RecordParser())->parseFields(substr($record, strlen($format->linePrefix)), $format);
            $rows[] = $this->row($targets, $assignments, $values, $source);
        }
        return $this->insert($load->duplicates(), $table, $columns, $rows);
    }

    /**
     * Returns what each field is read into, checked against the table: by default every column not generated.
     *
     * @param list<string>|null $listed
     * @return list<string>
     * @throws UnsupportedSqlException
     */
    public function targets(?array $listed, TableDefinition $definition, string $sql): array
    {
        if ($listed === null) {
            return array_values(array_filter($definition->columns, static fn (string $column): bool => !isset($definition->generatedExpressions[$column])));
        }
        $targets = [];
        foreach ($listed as $target) {
            if (isset($targets[strtolower($target)])) {
                throw new UnsupportedSqlException($sql, 'Duplicate LOAD DATA input target');
            }
            $targets[strtolower($target)] = $target[0] === '@' ? $target : $this->column($target, $definition, $sql);
        }
        return array_values($targets);
    }

    /**
     * Returns the SET assignments by column, each with its expression and the user variables it reads.
     *
     * @return array<string, array{Span, list<array{Span, string}>}>
     * @throws UnsupportedSqlException
     */
    public function assignments(LoadDataStatement $load, TableDefinition $definition, string $sql): array
    {
        $assignments = [];
        foreach ($load->assignments() as [$column, $value, $variables]) {
            $column = $this->column($column, $definition, $sql);
            if (isset($assignments[$column])) {
                throw new UnsupportedSqlException($sql, 'Duplicate LOAD DATA SET target');
            }
            $assignments[$column] = [$value, $variables];
        }
        return $assignments;
    }

    /**
     * Returns a column of the table, spelled as the table declares it.
     *
     * @throws UnsupportedSqlException When the table has no such column, or it is generated.
     */
    public function column(string $name, TableDefinition $definition, string $sql): string
    {
        foreach ($definition->columns as $column) {
            if (strcasecmp($column, $name) !== 0) {
                continue;
            }
            if (isset($definition->generatedExpressions[$column])) {
                throw new UnsupportedSqlException($sql, 'LOAD DATA cannot assign a generated column');
            }
            return $column;
        }
        throw new UnsupportedSqlException($sql, 'Unknown LOAD DATA target column');
    }

    /**
     * Returns the columns the statement writes, in the table's order.
     *
     * @param list<string> $targets
     * @param array<string, array{Span, list<array{Span, string}>}> $assignments
     * @return list<string>
     */
    public function columns(array $targets, array $assignments, TableDefinition $definition): array
    {
        $written = array_fill_keys(array_merge(array_filter($targets, static fn (string $target): bool => $target[0] !== '@'), array_keys($assignments)), true);
        return array_values(array_filter($definition->columns, static fn (string $column): bool => isset($written[$column])));
    }

    /**
     * Returns the expressions one line gives the columns it writes.
     *
     * @param list<string> $targets
     * @param array<string, array{Span, list<array{Span, string}>}> $assignments
     * @param list<string|null> $values
     * @return array<string, string>
     */
    public function row(array $targets, array $assignments, array $values, SourceText $source): array
    {
        $row = [];
        $variables = [];
        foreach ($targets as $index => $target) {
            $value = array_key_exists($index, $values) ? ($values[$index] === null ? 'NULL' : $this->valueRenderer->renderValue($values[$index])) : null;
            if ($target[0] === '@') {
                $variables[strtolower(substr($target, 1))] = $value ?? 'NULL';
                continue;
            }
            $row[$target] = $value ?? 'DEFAULT';
        }
        foreach ($assignments as $column => [$value, $reads]) {
            $edits = [];
            foreach ($reads as [$span, $name]) {
                if (isset($variables[$name])) {
                    $edits[] = [$span, $variables[$name]];
                }
            }
            $row[$column] = '(' . $source->withEdits($edits)->slice($value) . ')';
        }
        return $row;
    }

    /**
     * Returns the REPLACE, given REPLACE, or else the INSERT IGNORE of the rows.
     *
     * @param list<string> $columns
     * @param list<array<string, string>> $rows
     */
    public function insert(string $duplicates, string $table, array $columns, array $rows): string
    {
        $prefix = $duplicates === 'REPLACE' ? 'REPLACE INTO ' : 'INSERT IGNORE INTO ';
        $target = $prefix . $this->quoter->quote($table) . ' (' . implode(', ', array_map($this->quoter->quote(...), $columns)) . ')';
        if ($rows === []) {
            return $target . ' SELECT ' . implode(', ', array_map(fn (string $column): string => 'NULL AS ' . $this->quoter->quote($column), $columns)) . ' FROM DUAL WHERE FALSE';
        }
        return $target . ' VALUES ' . implode(', ', array_map(
            static fn (array $row): string => '(' . implode(', ', array_map(static fn (string $column): string => $row[$column] ?? 'DEFAULT', $columns)) . ')',
            $rows,
        ));
    }
}
