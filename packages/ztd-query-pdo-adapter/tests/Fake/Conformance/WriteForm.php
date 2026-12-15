<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * The statement forms that write rows MySQL builds from the values a statement gives.
 */
enum WriteForm: string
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
     * Returns the statement up to the table name.
     */
    public function verb(): string
    {
        return match ($this) {
            self::InsertIgnoreValues, self::InsertIgnoreSelect => 'INSERT IGNORE INTO',
            self::ReplaceValues, self::ReplaceSelect => 'REPLACE INTO',
            self::InsertValues, self::UpsertValues, self::InsertSet, self::InsertSelect => 'INSERT INTO',
        };
    }

    /**
     * Answers whether the rows come from a query, which cannot write `DEFAULT`.
     */
    public function selects(): bool
    {
        return in_array($this, [self::InsertSelect, self::InsertIgnoreSelect, self::ReplaceSelect], true);
    }

    /**
     * Answers whether the statement writes one row only.
     */
    public function writesOneRow(): bool
    {
        return $this === self::InsertSet;
    }

    /**
     * Answers whether what the table already holds can change the statement: a row it collides with.
     */
    public function collides(): bool
    {
        return in_array($this, [self::InsertIgnoreValues, self::ReplaceValues, self::UpsertValues, self::InsertIgnoreSelect, self::ReplaceSelect], true);
    }
}
