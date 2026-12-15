<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\MySql;

use Tests\Fake\Conformance\KeyForm;
use Tests\Fake\Conformance\KeyLayout;

/**
 * How a MySQL statement writes rows that may collide with the rows of the table and with each other.
 */
enum MySqlKeyForm: string implements KeyForm
{
    case Replace = 'REPLACE';
    case Upsert = 'INSERT ... ON DUPLICATE KEY UPDATE';
    case InsertIgnore = 'INSERT IGNORE';

    /**
     * {@inheritDoc}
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

    /**
     * {@inheritDoc}
     */
    public function fits(KeyLayout $layout): bool
    {
        return true;
    }
}
