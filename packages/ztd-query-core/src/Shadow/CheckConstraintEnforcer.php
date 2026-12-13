<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\TableDefinitionRegistry;

/**
 * Refuses a statement that leaves a row breaking a CHECK constraint, as the database refuses it.
 *
 * The database never sees the rows a simulated write produces, so it cannot check them; once the statement is
 * written into the shadow, the database is asked to evaluate the conditions against the session's rows instead.
 * Only a table whose rows the statement changed, or whose declaration it changed, is asked about: every other row
 * was asked about when it was written. A condition that is unknown (NULL) is kept, as the database keeps it.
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
     * Refuses the statement when a row it leaves breaks an enforced CHECK constraint.
     *
     * @param ShadowStore $rowsBefore Rows of the session before the statement
     * @param TableDefinitionRegistry $definitionsBefore What each table declared before the statement
     * @param string $sql The statement, for the refusal
     *
     * @throws SimulationException When a row breaks a constraint
     * @throws DatabaseException When the database cannot answer
     */
    public function enforce(ShadowStore $rowsBefore, TableDefinitionRegistry $definitionsBefore, string $sql): void
    {
        foreach ($this->registry->getAll() as $table => $definition) {
            $checks = array_filter($definition->checkConstraints, static fn (CheckConstraint $check): bool => $check->enforced);
            $rows = $this->store->get($table);
            $altered = $definitionsBefore->get($table) !== $definition;
            if ($checks === [] || $rows === [] || (!$altered && $rowsBefore->get($table) === $rows)) {
                continue;
            }
            $broken = $this->brokenKey($this->dialect->checkQuery($table, $checks));
            if ($broken !== null && isset($checks[$broken])) {
                throw $this->dialect->checkViolation($sql, $table, $checks[$broken], $altered);
            }
        }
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
}
