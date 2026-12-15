<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\Sqlite;

use Tests\Fake\Conformance\RowsSql;
use Tests\Fake\Conformance\WriteForm;

/**
 * The statement forms that write rows SQLite builds from the values a statement gives. SQLite has no `DEFAULT` in
 * VALUES.
 */
enum SqliteWriteForm: string implements WriteForm
{
    case InsertValues = 'INSERT ... VALUES';
    case InsertSelect = 'INSERT ... SELECT';
    case OrIgnoreValues = 'INSERT OR IGNORE ... VALUES';
    case OrIgnoreSelect = 'INSERT OR IGNORE ... SELECT';
    case OrReplaceValues = 'INSERT OR REPLACE ... VALUES';
    case ReplaceSelect = 'REPLACE ... SELECT';
    case DoNothingValues = 'INSERT ... VALUES ... ON CONFLICT DO NOTHING';
    case DoUpdateValues = 'INSERT ... VALUES ... ON CONFLICT (id) DO UPDATE';

    /**
     * {@inheritDoc}
     */
    public function label(): string
    {
        return $this->value;
    }

    /**
     * {@inheritDoc}
     */
    public function sql(string $table, array $columns, array $rows): string
    {
        $verb = match ($this) {
            self::OrIgnoreValues, self::OrIgnoreSelect => 'INSERT OR IGNORE INTO',
            self::OrReplaceValues => 'INSERT OR REPLACE INTO',
            self::ReplaceSelect => 'REPLACE INTO',
            self::InsertValues, self::InsertSelect, self::DoNothingValues, self::DoUpdateValues => 'INSERT INTO',
        };
        $head = "$verb $table (" . implode(', ', $columns) . ') ';
        $values = $head . 'VALUES ' . RowsSql::tuples($rows);

        return match ($this) {
            self::InsertSelect, self::OrIgnoreSelect, self::ReplaceSelect => $head . RowsSql::selected($rows),
            self::DoNothingValues => $values . ' ON CONFLICT DO NOTHING',
            self::DoUpdateValues => $values . ' ON CONFLICT (id) DO UPDATE SET k = 1',
            self::InsertValues, self::OrIgnoreValues, self::OrReplaceValues => $values,
        };
    }

    /**
     * {@inheritDoc}
     */
    public function takesDefault(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function writesOneRow(): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function collides(): bool
    {
        return !in_array($this, [self::InsertValues, self::InsertSelect], true);
    }
}
