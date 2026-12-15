<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * One generated write into the table `written`, rendered as the plain SQL an application would send.
 *
 * The table has a NOT NULL column without a default (`n`), a NOT NULL column with a default (`d`) and a nullable
 * column (`k`). One of `n` and `d` is the column under test: each row gives it a value, NULL or `DEFAULT`, or the
 * statement leaves it out of its column list. The other columns get values.
 */
final class WriteCase
{
    /**
     * Creates the table: a NOT NULL column without a default, one with a default, and a nullable one.
     */
    public const TABLE = 'CREATE TABLE written (id INT PRIMARY KEY, n VARCHAR(10) NOT NULL, d INT NOT NULL DEFAULT 7, k INT)';

    /**
     * Writes the row with id 1 the table holds before a write that may collide with it.
     */
    public const EXISTING = "INSERT INTO written (id, n, d, k) VALUES (1, 'old', 5, 9)";

    /**
     * Reads the rows of the table after the write.
     */
    public const READ = 'SELECT id, n, d, k FROM written ORDER BY id';

    /**
     * @param 'n'|'d' $column The column under test
     * @param list<CellChoice>|null $cells What each row gives the column, or null when the statement leaves it out
     */
    public function __construct(
        public readonly WriteForm $form,
        public readonly string $column,
        public readonly ?array $cells,
        public readonly int $rows,
        public readonly string $sqlMode,
        public readonly bool $existing,
    ) {
    }

    /**
     * Returns the statement.
     */
    /**
     * Returns the statements that fill the table before the write.
     *
     * @return list<string>
     */
    public function setup(): array
    {
        return $this->existing ? [self::EXISTING] : [];
    }

    /**
     * Returns the statement the case writes.
     */
    public function sql(): string
    {
        $columns = ['id', 'n', 'd'];
        if ($this->cells === null) {
            $columns = array_values(array_diff($columns, [$this->column]));
        }
        $rows = [];
        for ($row = 0; $row < $this->rows; $row++) {
            $rows[] = array_map(fn (string $column): string => $this->value($column, $row), $columns);
        }
        $verb = $this->form->verb() . ' written';
        if ($this->form->writesOneRow()) {
            return $verb . ' SET ' . implode(', ', array_map(static fn (string $column, string $value): string => "$column = $value", $columns, $rows[0]));
        }
        if ($this->form->selects()) {
            return $verb . ' (' . implode(', ', $columns) . ') ' . implode(' UNION ALL ', array_map(static fn (array $row): string => 'SELECT ' . implode(', ', $row), $rows));
        }
        $sql = $verb . ' (' . implode(', ', $columns) . ') VALUES ' . implode(', ', array_map(static fn (array $row): string => '(' . implode(', ', $row) . ')', $rows));

        return $this->form === WriteForm::UpsertValues ? $sql . ' ON DUPLICATE KEY UPDATE k = 1' : $sql;
    }

    /**
     * Returns what a row gives a column.
     */
    public function value(string $column, int $row): string
    {
        $value = match ($column) {
            'id' => (string) ($row + 1),
            'n' => "'v" . ($row + 1) . "'",
            default => (string) ($row + 11),
        };
        if ($column !== $this->column || $this->cells === null) {
            return $value;
        }

        return $this->cells[$row]->sql($value);
    }

    /**
     * Returns a name that tells the case apart.
     */
    public function name(): string
    {
        $cells = $this->cells === null
            ? sprintf('left out of %d %s', $this->rows, $this->rows === 1 ? 'row' : 'rows')
            : implode(', ', array_map(static fn (CellChoice $cell): string => $cell->value, $this->cells));

        return sprintf(
            '%s, %s: %s, %s, %s',
            $this->form->value,
            $this->column,
            $cells,
            $this->sqlMode === '' ? 'not strict' : 'strict',
            $this->existing ? 'over row 1' : 'empty table',
        );
    }
}
