<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\PostgreSql;

use Tests\Fake\Conformance\KeyForm;
use Tests\Fake\Conformance\KeyLayout;

/**
 * How a PostgreSQL statement writes rows that may collide with the rows of the table and with each other.
 */
enum PostgreSqlKeyForm: string implements KeyForm
{
    case Insert = 'INSERT';
    case DoNothing = 'ON CONFLICT DO NOTHING';
    case DoUpdateOnId = 'ON CONFLICT (id) DO UPDATE';
    case DoUpdateOnU = 'ON CONFLICT (u) DO UPDATE';

    /**
     * {@inheritDoc}
     */
    public function sql(array $rows): string
    {
        $insert = 'INSERT INTO keyed (id, u, v) VALUES ' . implode(', ', $rows);

        return match ($this) {
            self::Insert => $insert,
            self::DoNothing => $insert . ' ON CONFLICT DO NOTHING',
            self::DoUpdateOnId => $insert . ' ON CONFLICT (id) DO UPDATE SET v = EXCLUDED.v',
            self::DoUpdateOnU => $insert . ' ON CONFLICT (u) DO UPDATE SET v = EXCLUDED.v',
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
