<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Refuses a statement that leaves a row breaking a CHECK constraint, as the database refuses it.
 *
 * The database never sees the rows a simulated write produces, so it cannot check them; the database is asked to
 * evaluate the conditions against the rows instead. A mutation that writes rows one at a time asks about each row as
 * it writes it, through the row checks of the statement, so the refusal is the one the database gives the first row
 * it refuses, whatever else that row or a later one breaks. Once the statement is written into the shadow, every
 * other row it left is asked about, in the order the table holds them: the rows of a table whose declaration the
 * statement changed, and the rows it wrote without asking, such as the rows of a MERGE. Every other row was asked
 * about when it was written. A condition that is unknown (NULL) is kept, as the database keeps it.
 *
 * @phpstan-import-type Row from \ZtdQuery\Schema\TableDefinition
 */
final class CheckConstraintEnforcer
{
    /**
     * @param ShadowStore $store Rows of the session, after the statement
     * @param TableDefinitionRegistry $registry What each table declares, after the statement
     * @param CheckConstraintDialect $dialect Phrases the question in the dialect, and the refusal
     * @param ConnectionInterface $connection Database the question is asked of
     */
    public function __construct(
        private readonly ShadowStore $store,
        private readonly TableDefinitionRegistry $registry,
        private readonly CheckConstraintDialect $dialect,
        private readonly ConnectionInterface $connection,
    ) {
    }

    /**
     * Returns the row checks of one statement, which a mutation asks about each row it writes.
     *
     * @param string $sql The statement, for the refusal
     */
    public function forStatement(string $sql): StatementRowChecks
    {
        return new StatementRowChecks($this->store, $this->registry, $this->dialect, $this, $sql);
    }

    /**
     * Refuses the statement when a row it leaves breaks an enforced CHECK constraint.
     *
     * A row the row checks of the statement already answered for is not asked about again.
     *
     * @param ShadowStore $rowsBefore Rows of the session before the statement
     * @param TableDefinitionRegistry $definitionsBefore What each table declared before the statement
     * @param string $sql The statement, for the refusal
     * @param StatementRowChecks|null $checked The row checks the statement's mutation asked, or null when it asked none
     *
     * @throws SimulationException When a row breaks a constraint
     * @throws DatabaseException When the database cannot answer
     */
    public function enforce(ShadowStore $rowsBefore, TableDefinitionRegistry $definitionsBefore, string $sql, ?StatementRowChecks $checked = null): void
    {
        $checked ??= $this->forStatement($sql);
        foreach ($this->registry->getAll() as $table => $definition) {
            $rows = $this->store->get($table);
            $altered = $definitionsBefore->get($table) !== $definition;
            if ($rows === [] || (!$altered && $rowsBefore->get($table) === $rows) || $checked->enforcedChecks($table) === []) {
                continue;
            }
            $refusal = $checked->firstRefusal($table, $altered ? $rows : $this->newRows($rowsBefore->get($table), $rows), $altered);
            if ($refusal !== null) {
                throw $refusal;
            }
        }
    }

    /**
     * Answers the rows a table holds after the statement that it did not hold before, in the order it holds them.
     *
     * @param array<int, Row> $before Rows of the table before the statement
     * @param array<int, Row> $after Rows of the table after the statement
     *
     * @return array<int, Row> The rows of `$after` that no row of `$before` equals
     */
    public function newRows(array $before, array $after): array
    {
        $held = array_flip(array_map('serialize', $before));

        return array_filter($after, static fn (array $row): bool => !isset($held[serialize($row)]));
    }

    /**
     * Runs the question and answers the key of the constraint it reports, or null when it reports none.
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function brokenKey(string $query): ?int
    {
        $statement = $this->connection->query($query);
        if ($statement === false) {
            throw new DatabaseException('The database could not evaluate the CHECK constraints of the written rows.');
        }
        $row = $statement->fetchAll()[0] ?? [];
        $value = array_values($row)[0] ?? null;

        return is_int($value) || (is_string($value) && is_numeric($value)) || is_float($value) ? (int) $value : null;
    }

    /**
     * Runs a query and answers the values of its first row, as text or NULL.
     *
     * @return list<string|null> The values, in the order of the columns
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function values(string $query): array
    {
        $statement = $this->connection->query($query);
        if ($statement === false) {
            throw new DatabaseException('The database could not describe the refused row.');
        }
        $values = [];
        foreach ($statement->fetchAll()[0] ?? [] as $value) {
            $values[] = $value === null || is_string($value) ? $value : (is_scalar($value) ? (string) $value : null);
        }

        return $values;
    }
}
