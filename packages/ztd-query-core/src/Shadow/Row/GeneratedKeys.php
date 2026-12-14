<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Row;

use ZtdQuery\Connection\ResultColumn;
use ZtdQuery\Connection\ResultSet;

/**
 * The keys a simulated insert gave the rows of a generated key column, read off the rows the statement produced.
 *
 * Which key a row gets can depend on values only known when the statement runs, such as a parameter bound to NULL, so
 * it is read off the rows rather than decided when the statement is rewritten. Each row of the rewritten statement
 * carries, under {@see self::MARKER}, whether the database generated its key (1) or the statement gave it (0). The
 * marker is taken off the rows before they are written, and what is kept is the keys generated, in increasing order,
 * as a database generates them, and the largest key of a row, generated or given.
 *
 * @example Read the keys of the rows an insert produced
 *     $rows = new \ZtdQuery\Connection\ResultSet([['id' => 7, '__ztd_generated' => 0], ['id' => 8, '__ztd_generated' => 1]], []);
 *     [$written, $keys] = (new \ZtdQuery\Shadow\Row\GeneratedKeys('users', 'id'))->read($rows);
 *     $written->rows // => [['id' => 7], ['id' => 8]]
 *     [$keys->first(), $keys->largest] // => [8, 8]
 */
final class GeneratedKeys
{
    /**
     * The result column that tells whether the database generated a row's key.
     */
    public const MARKER = '__ztd_generated';

    /**
     * @param string|null $table The table written, or null when it has no generated key column
     * @param string|null $column Its generated key column, or null when it has none
     * @param int $listed How many rows the statement lists before it runs, as `VALUES` does, or 0 when it cannot tell, as for the rows of a query
     * @param list<int> $generated The keys generated for the rows, in increasing order
     * @param int|null $largest The largest key of a row, generated or given, or null when no row had one
     */
    public function __construct(
        public readonly ?string $table = null,
        public readonly ?string $column = null,
        public readonly int $listed = 0,
        public readonly array $generated = [],
        public readonly ?int $largest = null,
    ) {
    }

    /**
     * Answers the first key generated for a row, which a database reports as the statement's insert id, or null when
     * none was.
     */
    public function first(): ?int
    {
        return $this->generated[0] ?? null;
    }

    /**
     * Takes the marker off the rows, and reads their keys.
     *
     * @return array{ResultSet, self} The rows without the marker, and their keys
     */
    public function read(ResultSet $resultSet): array
    {
        if ($this->column === null) {
            return [$resultSet, $this];
        }
        $generated = [];
        $largest = null;
        $rows = [];
        foreach ($resultSet->rows as $index => $row) {
            $key = self::integer($row[$this->column] ?? null);
            if ($key !== null) {
                $largest = max($largest ?? $key, $key);
                $generated = self::integer($row[self::MARKER] ?? null) === 1 ? [...$generated, $key] : $generated;
            }
            unset($row[self::MARKER]);
            $rows[$index] = $row;
        }
        sort($generated);
        $columns = array_values(array_filter($resultSet->columns, static fn (ResultColumn $column): bool => $column->name !== self::MARKER));

        return [new ResultSet($rows, $columns), new self($this->table, $this->column, $this->listed, $generated, $largest)];
    }

    /**
     * Answers the whole number a value stands for, a driver answering an integer as an int or as its text.
     */
    public static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        $parsed = is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;

        return is_int($parsed) ? $parsed : null;
    }
}
