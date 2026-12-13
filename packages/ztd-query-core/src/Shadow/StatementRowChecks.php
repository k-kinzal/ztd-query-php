<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Rewrite\CheckConstraintDialect;
use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\RowChecks;

/**
 * Asks the database, for one statement, which CHECK constraint each row it writes breaks first.
 *
 * The database is asked about a set of rows with one query, by putting them in the place of the table's rows while
 * the query is phrased. A set in which no row breaks a constraint is settled by that one query; otherwise it is
 * halved until each row that breaks one is asked about alone. The answer for each row is kept for the rest of the
 * statement, so a row asked about again costs nothing.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class StatementRowChecks implements RowChecks
{
    /**
     * The key of the first constraint each row breaks, or null, by table and by the row's serialization.
     *
     * @var array<string, array<string, int|null>>
     */
    private array $verdicts = [];

    /**
     * The constraints each table's answers were given for.
     *
     * @var array<string, array<int, CheckConstraint>>
     */
    private array $answeredFor = [];

    /**
     * @param ShadowStore $store Rows of the session, whose place the asked rows take while a question is phrased
     * @param TableDefinitionRegistry $registry What each table declares
     * @param CheckConstraintDialect $dialect Phrases the question in the dialect, and the refusal
     * @param CheckConstraintEnforcer $enforcer Asks the database a phrased question
     * @param string $sql The statement, for the refusal
     */
    public function __construct(
        private readonly ShadowStore $store,
        private readonly TableDefinitionRegistry $registry,
        private readonly CheckConstraintDialect $dialect,
        private readonly CheckConstraintEnforcer $enforcer,
        private readonly string $sql,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function prepare(string $tableName, array $rows): void
    {
        $checks = $this->enforcedChecks($tableName);
        if ($checks === []) {
            return;
        }
        $unknown = [];
        foreach ($rows as $row) {
            $key = serialize($row);
            if (!array_key_exists($key, $this->verdicts[$tableName])) {
                $unknown[$key] = $row;
            }
        }
        if ($unknown !== []) {
            $this->evaluate($tableName, $checks, $unknown);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function refusal(string $tableName, array $row): ?SimulationException
    {
        return $this->firstRefusal($tableName, [$row], false);
    }

    /**
     * Answers the refusal the database gives the first of the rows that breaks a CHECK constraint of the table.
     *
     * @param string $tableName The table the rows are written to
     * @param array<int, Row> $rows The rows, in the order the database checks them
     * @param bool $altered Whether the statement changed what the table declares, rather than only its rows
     *
     * @return SimulationException|null The refusal, or null when every row keeps every enforced constraint
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function firstRefusal(string $tableName, array $rows, bool $altered): ?SimulationException
    {
        $this->prepare($tableName, $rows);
        $checks = $this->answeredFor[$tableName] ?? [];
        foreach ($rows as $row) {
            $broken = $this->verdicts[$tableName][serialize($row)] ?? null;
            if ($broken !== null && isset($checks[$broken])) {
                return $this->dialect->checkViolation($this->sql, $tableName, $checks[$broken], $altered, $altered ? null : $this->failingRow($tableName, $row));
            }
        }

        return null;
    }

    /**
     * Answers a row as the database describes it when it refuses the row, asking with the table holding only it.
     *
     * @param Row $row The row refused
     *
     * @return list<string|null>|null The value of each column as the database writes it, or null when the refusal does not describe the row
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function failingRow(string $tableName, array $row): ?array
    {
        $columns = $this->registry->get($tableName)->columns ?? [];
        if ($columns === []) {
            return null;
        }
        $session = $this->store->snapshot();
        $this->store->set($tableName, [$row]);
        try {
            $query = $this->dialect->failingRowQuery($tableName, $columns);
        } finally {
            $this->store->restore($session);
        }

        return $query === null ? null : $this->enforcer->values($query);
    }

    /**
     * Answers the enforced constraints of a table, and forgets the answers given for constraints it no longer has.
     *
     * @return array<int, CheckConstraint> The constraints by their key in the declaration
     */
    public function enforcedChecks(string $tableName): array
    {
        $checks = array_filter(
            $this->registry->get($tableName)->checkConstraints ?? [],
            static fn (CheckConstraint $check): bool => $check->enforced,
        );
        if (($this->answeredFor[$tableName] ?? null) !== $checks) {
            $this->answeredFor[$tableName] = $checks;
            $this->verdicts[$tableName] = [];
        }

        return $checks;
    }

    /**
     * Asks about rows together, and halves a set in which a row breaks a constraint until each such row is alone.
     *
     * @param non-empty-array<int, CheckConstraint> $checks The enforced constraints of the table
     * @param array<string, Row> $rows The rows, by their serialization
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function evaluate(string $tableName, array $checks, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $broken = $this->ask($tableName, $checks, array_values($rows));
        if ($broken === null || count($rows) === 1) {
            foreach (array_keys($rows) as $key) {
                $this->verdicts[$tableName][$key] = $broken;
            }

            return;
        }
        $half = intdiv(count($rows), 2);
        $this->evaluate($tableName, $checks, array_slice($rows, 0, $half, true));
        $this->evaluate($tableName, $checks, array_slice($rows, $half, null, true));
    }

    /**
     * Answers the key of the first constraint the rows break, phrasing the question as if the table held only them.
     *
     * @param non-empty-array<int, CheckConstraint> $checks The enforced constraints of the table
     * @param list<Row> $rows The rows asked about
     *
     * @throws DatabaseException When the database cannot answer
     */
    public function ask(string $tableName, array $checks, array $rows): ?int
    {
        $session = $this->store->snapshot();
        $this->store->set($tableName, $rows);
        try {
            $query = $this->dialect->checkQuery($tableName, $checks);
        } finally {
            $this->store->restore($session);
        }
        $broken = $this->enforcer->brokenKey($query);

        return $broken !== null && isset($checks[$broken]) ? $broken : null;
    }
}
