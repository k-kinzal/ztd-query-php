<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * How a {@see KeyCase} writes rows that may collide with the rows of the table and with each other.
 */
enum KeyForm: string
{
    case Replace = 'REPLACE';
    case Upsert = 'INSERT ... ON DUPLICATE KEY UPDATE';
    case InsertIgnore = 'INSERT IGNORE';

    /**
     * Returns the statement that writes the rows, each given as its VALUES tuple.
     *
     * @param list<string> $rows
     */
    public function sql(array $rows): string
    {
        $values = implode(', ', $rows);

        return match ($this) {
            self::Replace => 'REPLACE INTO keyed (id, u, v) VALUES ' . $values,
            self::Upsert => 'INSERT INTO keyed (id, u, v) VALUES ' . $values . ' ON DUPLICATE KEY UPDATE v = VALUES(v)',
            self::InsertIgnore => 'INSERT IGNORE INTO keyed (id, u, v) VALUES ' . $values,
        };
    }
}
