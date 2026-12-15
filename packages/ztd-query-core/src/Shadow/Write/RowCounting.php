<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Schema\TableDefinition;

/**
 * How a database counts the rows a write affects, row by row.
 *
 * Each method answers for one row of the write, against the rows the table holds when the row is written, so the
 * count of a statement is the sum of its rows. Databases count the same change differently: MySQL counts a REPLACE
 * that deletes a row as two, and an ON DUPLICATE KEY UPDATE that changes a row as two.
 *
 * @phpstan-import-type Row from TableDefinition
 */
interface RowCounting
{
    /**
     * Returns how many rows inserting a row that collides with none counts as.
     *
     * @param Row $row
     */
    public function inserted(array $row): int;

    /**
     * Returns how many rows a REPLACE of a row counts as: the rows it deletes and the row it writes.
     *
     * @param Row $row The row written
     * @param array<int, Row> $existingRows The rows of the table before the row is written
     */
    public function replaced(array $row, array $existingRows): int;

    /**
     * Returns how many rows an update of a row by an upsert counts as.
     *
     * @param Row $before The row before the update
     * @param Row $after The row after it
     */
    public function updated(array $before, array $after): int;
}
