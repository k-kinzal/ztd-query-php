<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Schema\TableDefinition;

/**
 * A row a write proposes for its table, before the database's rules decide whether it is written.
 *
 * The database evaluates every value of the row; what remains for the {@see RowRequirement}s of a
 * {@see WritePolicy} is to decide, from the values and from where each comes from, whether the row is refused. Each
 * column the row says nothing about came from the statement ({@see ValueSource::Given}).
 *
 * @phpstan-import-type Row from TableDefinition
 *
 * @example A row whose name column takes its own default
 *     (new \ZtdQuery\Shadow\Write\ProposedRow(['id' => 1, 'name' => null], ['name' => \ZtdQuery\Shadow\Write\ValueSource::Omitted]))->source('name') // => \ZtdQuery\Shadow\Write\ValueSource::Omitted
 */
final class ProposedRow
{
    /**
     * Holds the row.
     *
     * @param Row $values The value of each column, as the database evaluated it
     * @param array<string, ValueSource> $sources Where the value of a column comes from, for the columns the write tells
     */
    public function __construct(
        public readonly array $values,
        public readonly array $sources = [],
    ) {
    }

    /**
     * Returns a row whose listed columns take their own default, as a statement that names one set of columns for
     * every row proposes them.
     *
     * @param Row $values
     * @param list<string> $omittedColumns
     *
     * @example
     *     \ZtdQuery\Shadow\Write\ProposedRow::omitting(['id' => 1, 'name' => null], ['name'])->source('name') // => \ZtdQuery\Shadow\Write\ValueSource::Omitted
     */
    public static function omitting(array $values, array $omittedColumns): self
    {
        return new self($values, array_fill_keys($omittedColumns, ValueSource::Omitted));
    }

    /**
     * Returns the values of each row, in order.
     *
     * @param list<self> $rows
     *
     * @return list<Row>
     *
     * @example
     *     \ZtdQuery\Shadow\Write\ProposedRow::valuesOf([new \ZtdQuery\Shadow\Write\ProposedRow(['id' => 1])]) // => [['id' => 1]]
     */
    public static function valuesOf(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[] = $row->values;
        }

        return $values;
    }

    /**
     * Returns where the value of a column comes from.
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\ProposedRow(['id' => 1]))->source('id') // => \ZtdQuery\Shadow\Write\ValueSource::Given
     */
    public function source(string $column): ValueSource
    {
        return $this->sources[$column] ?? ValueSource::Given;
    }

    /**
     * Returns the columns that take their own default, in the order the row tells them.
     *
     * @return list<string>
     *
     * @example
     *     \ZtdQuery\Shadow\Write\ProposedRow::omitting(['id' => 1, 'name' => null], ['name'])->omittedColumns() // => ['name']
     */
    public function omittedColumns(): array
    {
        $columns = [];
        foreach ($this->sources as $column => $source) {
            if ($source === ValueSource::Omitted) {
                $columns[] = $column;
            }
        }

        return $columns;
    }
}
