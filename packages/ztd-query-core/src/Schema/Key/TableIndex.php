<?php

declare(strict_types=1);

namespace ZtdQuery\Schema\Key;

/**
 * An index a table holds under its own name, as `CREATE INDEX` creates one.
 *
 * A unique index over plain columns is a key of the table: a row may not repeat another row's values in its columns
 * unless one of them is NULL. An index ZTD cannot model, such as one over an expression, with a collation of its own
 * or with a WHERE clause, is opaque: its name is known, but not which rows it lets in, so a write to a table with an
 * opaque unique index cannot be simulated.
 *
 * Indexes a table creates for its own PRIMARY KEY and UNIQUE constraints are not held here: they have no name a
 * statement can use.
 *
 * @example A unique index over one column
 *     $index = new \ZtdQuery\Schema\Key\TableIndex('users_email', ['email'], true);
 *     $index->isKey() // => true
 */
final class TableIndex
{
    /**
     * @param string $name The index's name, as the statement that created it spells it
     * @param list<string> $columns The indexed columns in key order, or none when the index is opaque
     * @param bool $unique Whether the index refuses a row that repeats another row's values
     * @param bool $modeled Whether ZTD knows which rows the index lets in; false for an opaque index
     */
    public function __construct(
        public readonly string $name,
        public readonly array $columns,
        public readonly bool $unique,
        public readonly bool $modeled = true,
    ) {
    }

    /**
     * Returns an index whose name is known but not what it lets in.
     *
     * @example An expression index read from the database
     *     \ZtdQuery\Schema\Key\TableIndex::opaque('users_lower_email', true)->modeled // => false
     */
    public static function opaque(string $name, bool $unique): self
    {
        return new self($name, [], $unique, false);
    }

    /**
     * Answers whether the index is a key of the table: unique, and over columns ZTD knows.
     */
    public function isKey(): bool
    {
        return $this->unique && $this->modeled && $this->columns !== [];
    }

    /**
     * Answers whether the index refuses rows ZTD cannot tell it refuses.
     */
    public function isOpaqueKey(): bool
    {
        return $this->unique && !$this->modeled;
    }

    /**
     * Answers whether the index has a name, compared as SQL compares unquoted names: ASCII letters in any case.
     */
    public function isNamed(string $name): bool
    {
        return strcasecmp($this->name, $name) === 0;
    }

    /**
     * Returns the index with a column renamed.
     */
    public function withRenamedColumn(string $from, string $to): self
    {
        return new self(
            $this->name,
            array_map(static fn (string $column): string => strcasecmp($column, $from) === 0 ? $to : $column, $this->columns),
            $this->unique,
            $this->modeled,
        );
    }

    /**
     * Answers whether the index names a column.
     */
    public function covers(string $column): bool
    {
        foreach ($this->columns as $indexed) {
            if (strcasecmp($indexed, $column) === 0) {
                return true;
            }
        }

        return false;
    }
}
