<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\MySql;

use Tests\Fake\Conformance\RowsSql;
use Tests\Fake\Conformance\WriteForm;

/**
 * The statement forms that write rows MySQL builds from the values a statement gives.
 */
enum MySqlWriteForm: string implements WriteForm
{
    case InsertValues = 'INSERT ... VALUES';
    case InsertIgnoreValues = 'INSERT IGNORE ... VALUES';
    case ReplaceValues = 'REPLACE ... VALUES';
    case UpsertValues = 'INSERT ... VALUES ... ON DUPLICATE KEY UPDATE';
    case InsertSet = 'INSERT ... SET';
    case InsertSelect = 'INSERT ... SELECT';
    case InsertIgnoreSelect = 'INSERT IGNORE ... SELECT';
    case ReplaceSelect = 'REPLACE ... SELECT';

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
            self::InsertIgnoreValues, self::InsertIgnoreSelect => 'INSERT IGNORE INTO',
            self::ReplaceValues, self::ReplaceSelect => 'REPLACE INTO',
            self::InsertValues, self::UpsertValues, self::InsertSet, self::InsertSelect => 'INSERT INTO',
        };

        return match ($this) {
            self::InsertSet => "$verb $table SET " . implode(', ', array_map(static fn (string $column, string $value): string => "$column = $value", $columns, $rows[0])),
            self::InsertSelect, self::InsertIgnoreSelect, self::ReplaceSelect => "$verb $table (" . implode(', ', $columns) . ') ' . RowsSql::selected($rows),
            self::UpsertValues => "$verb $table (" . implode(', ', $columns) . ') VALUES ' . RowsSql::tuples($rows) . ' ON DUPLICATE KEY UPDATE k = 1',
            self::InsertValues, self::InsertIgnoreValues, self::ReplaceValues => "$verb $table (" . implode(', ', $columns) . ') VALUES ' . RowsSql::tuples($rows),
        };
    }

    /**
     * {@inheritDoc}
     */
    public function takesDefault(): bool
    {
        return !in_array($this, [self::InsertSelect, self::InsertIgnoreSelect, self::ReplaceSelect], true);
    }

    /**
     * {@inheritDoc}
     */
    public function writesOneRow(): bool
    {
        return $this === self::InsertSet;
    }

    /**
     * {@inheritDoc}
     */
    public function collides(): bool
    {
        return in_array($this, [self::InsertIgnoreValues, self::ReplaceValues, self::UpsertValues, self::InsertIgnoreSelect, self::ReplaceSelect], true);
    }
}
