<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Schema\TableDefinition;

/**
 * How a database that has REPLACE counts the rows it affects: MySQL counts the rows a REPLACE deletes as well as the
 * row it writes, SQLite the row it writes alone.
 *
 * A REPLACE is counted only by the policy of a database whose counting is a ReplaceCounting; any other leaves the
 * count to be read off the table.
 *
 * @phpstan-import-type Row from TableDefinition
 */
interface ReplaceCounting extends RowCounting
{
    /**
     * Returns how many rows a REPLACE of a row counts as.
     *
     * @param Row $row The row written
     * @param array<int, Row> $existingRows The rows of the table before the row is written
     */
    public function replaced(array $row, array $existingRows): int;
}
