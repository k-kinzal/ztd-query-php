<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation;

use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\TableDefinition;

/**
 * Answers whether a row a statement writes keeps the CHECK constraints of its table, as the database evaluates them.
 *
 * A database checks the CHECK constraints of each row as it writes it, after the row's NOT NULL columns and before
 * its keys, and stops at the first row it refuses. So a mutation asks about each row at that point, in the order it
 * writes the rows, and the refusal is the one the database gives the first row that breaks a constraint. Asking
 * about the rows of a statement together first lets the database answer for all of them at once.
 *
 * @phpstan-import-type Row from TableDefinition
 */
interface RowChecks
{
    /**
     * Asks about several rows of a table at once, so that the questions about each of them need no further query.
     *
     * @param string $tableName The table the rows are written to
     * @param array<int, Row> $rows The rows, as they would be stored
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function prepare(string $tableName, array $rows): void;

    /**
     * Answers the refusal the database gives a row that breaks a CHECK constraint of its table.
     *
     * @param string $tableName The table the row is written to
     * @param Row $row The row, as it would be stored
     *
     * @return SimulationException|null The refusal, or null when the row keeps every enforced constraint
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function refusal(string $tableName, array $row): ?SimulationException;
}
