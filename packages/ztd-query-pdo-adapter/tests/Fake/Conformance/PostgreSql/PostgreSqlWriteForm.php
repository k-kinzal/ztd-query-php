<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\PostgreSql;

use Tests\Fake\Conformance\RowsSql;
use Tests\Fake\Conformance\WriteForm;

/**
 * The statement forms that write rows PostgreSQL builds from the values a statement gives.
 */
enum PostgreSqlWriteForm: string implements WriteForm
{
    case InsertValues = 'INSERT ... VALUES';
    case InsertSelect = 'INSERT ... SELECT';
    case DoNothingValues = 'INSERT ... VALUES ... ON CONFLICT DO NOTHING';
    case DoUpdateValues = 'INSERT ... VALUES ... ON CONFLICT (id) DO UPDATE';
    case DoUpdateSelect = 'INSERT ... SELECT ... ON CONFLICT (id) DO UPDATE';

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
        $head = "INSERT INTO $table (" . implode(', ', $columns) . ') ';
        $selected = $head . RowsSql::selected($rows);
        $values = $head . 'VALUES ' . RowsSql::tuples($rows);

        return match ($this) {
            self::InsertValues => $values,
            self::InsertSelect => $selected,
            self::DoNothingValues => $values . ' ON CONFLICT DO NOTHING',
            self::DoUpdateValues => $values . ' ON CONFLICT (id) DO UPDATE SET k = 1',
            self::DoUpdateSelect => $selected . ' ON CONFLICT (id) DO UPDATE SET k = 1',
        };
    }

    /**
     * {@inheritDoc}
     */
    public function takesDefault(): bool
    {
        return !in_array($this, [self::InsertSelect, self::DoUpdateSelect], true);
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
        return in_array($this, [self::DoNothingValues, self::DoUpdateValues, self::DoUpdateSelect], true);
    }
}
