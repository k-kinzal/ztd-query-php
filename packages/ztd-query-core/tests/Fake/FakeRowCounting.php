<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Shadow\Write\ReplaceCounting;

/**
 * Counts rows by numbers no table diff produces, so a test can tell the mutation asked it: 10 an inserted row, 100
 * plus the rows the table held a replaced row, and 1000 an update.
 */
final class FakeRowCounting implements ReplaceCounting
{
    /**
     * Returns 10 for any inserted row.
     */
    public function inserted(array $row): int
    {
        return 10;
    }

    /**
     * Returns 100 plus the number of rows the table holds before the row is written.
     */
    public function replaced(array $row, array $existingRows): int
    {
        return 100 + count($existingRows);
    }

    /**
     * Returns 1000 for any update.
     */
    public function updated(array $before, array $after): int
    {
        return 1000;
    }
}
