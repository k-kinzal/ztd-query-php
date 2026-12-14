<?php

declare(strict_types=1);

namespace SqlFixture\Plan;

/**
 * One end of a relation: a table and the columns of it that take part.
 *
 * Written `order.id`, or `order.(shop_id, no)` for a composite key, following
 * the reference syntax of DBML.
 */
final class ColumnRef
{
    /**
     * @param list<string> $columns
     * @throws Exception\EmptyTableNameException
     * @throws Exception\MissingEndpointColumnsException
     */
    public function __construct(
        public readonly string $table,
        public readonly array $columns,
    ) {
        if ($table === '') {
            throw new Exception\EmptyTableNameException();
        }
        if ($columns === []) {
            throw new Exception\MissingEndpointColumnsException($table);
        }
    }

    /**
     * Returns of.
     */
    public static function of(string $table, string ...$columns): self
    {
        return new self($table, array_values($columns));
    }

    /**
     * Read an endpoint written as `order.id` or `order.(shop_id, no)`.
     *
     * @throws Exception\EmptyTableNameException
     * @throws Exception\MissingEndpointColumnsException
     * @throws Exception\UnexpectedPlanTokenException
     */
    public static function from(string $reference): self
    {
        $separator = strpos($reference, '.');
        if ($separator === false) {
            throw new Exception\UnexpectedPlanTokenException($reference, strlen($reference), "'.' after the table name");
        }

        $table = trim(substr($reference, 0, $separator), '`" ');
        $columns = trim(substr($reference, $separator + 1), " \n\r\t\v\x00");

        if (str_starts_with($columns, '(')) {
            if (!str_ends_with($columns, ')')) {
                throw new Exception\UnexpectedPlanTokenException($reference, strlen($reference), "')'");
            }

            $columns = substr($columns, 1, -1);
        }

        $names = array_values(array_filter(array_map(
            static fn (string $column): string => trim($column, '`" '),
            explode(',', $columns)
        ), static fn (string $column): bool => $column !== ''));

        return new self($table, $names);
    }

    /**
     * Returns is composite.
     */
    public function isComposite(): bool
    {
        return count($this->columns) > 1;
    }

    /**
     * Whether both ends name the same table and columns.
     */
    public function equals(self $other): bool
    {
        return $this->table === $other->table && $this->columns === $other->columns;
    }

    /**
     * Returns to string.
     */
    public function toString(): string
    {
        if (!$this->isComposite()) {
            return $this->table . '.' . $this->columns[0];
        }

        return $this->table . '.(' . implode(', ', $this->columns) . ')';
    }

    /**
     * Returns the canonical textual representation.
     */
    public function __toString(): string
    {
        return $this->toString();
    }
}
