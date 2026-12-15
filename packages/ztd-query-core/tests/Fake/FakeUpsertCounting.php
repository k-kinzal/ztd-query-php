<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Shadow\Write\RowCounting;

/**
 * Counts the rows of a database that has no REPLACE: 10 an inserted row and 1000 an update.
 */
final class FakeUpsertCounting implements RowCounting
{
    /**
     * Returns 10 for any inserted row.
     */
    public function inserted(array $row): int
    {
        return 10;
    }

    /**
     * Returns 1000 for any update.
     */
    public function updated(array $before, array $after): int
    {
        return 1000;
    }
}
