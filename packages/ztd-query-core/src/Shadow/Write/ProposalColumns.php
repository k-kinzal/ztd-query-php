<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Connection\ResultColumn;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Schema\TableDefinition;

/**
 * The columns a write's result select carries next to each row, telling where the value of a column comes from.
 *
 * Whether a column takes its own default can differ from one row of a statement to the next: `VALUES (1, NULL),
 * (2, DEFAULT)` gives the second column of the first row and leaves it to its default in the second. For each column
 * it names, every row of the result select carries `__ztd_omitted_<column>`, 1 when the column takes its own default
 * and 0 when the statement gives it a value. Reading the result turns each row into a {@see ProposedRow} and takes
 * these columns out of the rows.
 *
 * @phpstan-import-type Row from TableDefinition
 *
 * @example The column a row carries for a column
 *     (new \ZtdQuery\Shadow\Write\ProposalColumns(['name']))->carried() // => ['__ztd_omitted_name']
 */
final class ProposalColumns
{
    /**
     * Prefixes the name of the result column that tells whether a column takes its own default.
     */
    public const OMITTED_PREFIX = '__ztd_omitted_';

    /**
     * Names the columns each row tells about.
     *
     * @param list<string> $columns
     */
    public function __construct(public readonly array $columns = [])
    {
    }

    /**
     * Returns the name of the result column that tells whether a column takes its own default.
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\ProposalColumns())->omitted('name') // => '__ztd_omitted_name'
     */
    public function omitted(string $column): string
    {
        return self::OMITTED_PREFIX . $column;
    }

    /**
     * Returns every result column the rows carry for the columns, in the order the result select lists them.
     *
     * @return list<string>
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\ProposalColumns(['a', 'b']))->carried() // => ['__ztd_omitted_a', '__ztd_omitted_b']
     */
    public function carried(): array
    {
        return array_map($this->omitted(...), $this->columns);
    }

    /**
     * Returns the result with the carried columns taken out, and the row each result row proposes, or null for the
     * rows when the columns name none, so that the rows say nothing about where their values come from.
     *
     * @return array{ResultSet, list<ProposedRow>|null}
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\ProposalColumns(['n']))->read(new \ZtdQuery\Connection\ResultSet([['n' => null, '__ztd_omitted_n' => 1]], []))[1][0]->source('n') // => \ZtdQuery\Shadow\Write\ValueSource::Omitted
     */
    public function read(ResultSet $resultSet): array
    {
        if ($this->columns === []) {
            return [$resultSet, null];
        }
        $carried = array_fill_keys($this->carried(), true);
        $rows = [];
        $proposals = [];
        foreach ($resultSet->rows as $index => $row) {
            $values = array_diff_key($row, $carried);
            $rows[$index] = $values;
            $proposals[] = new ProposedRow($values, $this->sources($row));
        }
        $columns = array_values(array_filter($resultSet->columns, static fn (ResultColumn $column): bool => !isset($carried[$column->name])));

        return [new ResultSet($rows, $columns), $proposals];
    }

    /**
     * Returns where the value of each named column of a result row comes from.
     *
     * @param Row $row The result row, with the carried columns
     *
     * @return array<string, ValueSource>
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\ProposalColumns(['n']))->sources(['n' => 'a', '__ztd_omitted_n' => '0']) // => ['n' => \ZtdQuery\Shadow\Write\ValueSource::Given]
     */
    public function sources(array $row): array
    {
        $sources = [];
        foreach ($this->columns as $column) {
            $omitted = $row[$this->omitted($column)] ?? null;
            $sources[$column] = $omitted === 1 || $omitted === '1' ? ValueSource::Omitted : ValueSource::Given;
        }

        return $sources;
    }
}
