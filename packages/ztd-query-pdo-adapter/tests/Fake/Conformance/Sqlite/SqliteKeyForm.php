<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\Sqlite;

use Tests\Fake\Conformance\KeyForm;
use Tests\Fake\Conformance\KeyLayout;

/**
 * How a SQLite statement writes rows that may collide with the rows of the table and with each other.
 */
enum SqliteKeyForm: string implements KeyForm
{
    case Insert = 'INSERT';
    case OrIgnore = 'INSERT OR IGNORE';
    case OrReplace = 'INSERT OR REPLACE';
    case DoNothing = 'ON CONFLICT DO NOTHING';
    case DoUpdateOnId = 'ON CONFLICT (id) DO UPDATE';
    case DoUpdateOnU = 'ON CONFLICT (u) DO UPDATE';

    /**
     * {@inheritDoc}
     */
    public function sql(array $rows): string
    {
        $values = ' INTO keyed (id, u, v) VALUES ' . implode(', ', $rows);

        return match ($this) {
            self::Insert => 'INSERT' . $values,
            self::OrIgnore => 'INSERT OR IGNORE' . $values,
            self::OrReplace => 'INSERT OR REPLACE' . $values,
            self::DoNothing => 'INSERT' . $values . ' ON CONFLICT DO NOTHING',
            self::DoUpdateOnId => 'INSERT' . $values . ' ON CONFLICT (id) DO UPDATE SET v = excluded.v',
            self::DoUpdateOnU => 'INSERT' . $values . ' ON CONFLICT (u) DO UPDATE SET v = excluded.v',
        };
    }

    /**
     * {@inheritDoc}
     *
     * A conflict target over `u` is left out where no key covers `u`: SQLite refuses the statement, and ZTD, which does
     * not know the unique indexes a table may have besides its declared keys, takes the target as a key (#1652).
     */
    public function fits(KeyLayout $layout): bool
    {
        return $this !== self::DoUpdateOnU || $layout->keysU();
    }
}
