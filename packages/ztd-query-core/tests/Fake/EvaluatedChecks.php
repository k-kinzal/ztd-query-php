<?php

declare(strict_types=1);

namespace Tests\Fake;

use ZtdQuery\Schema\CheckConstraint;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\CheckConstraintEnforcer;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\StatementRowChecks;

/**
 * A session whose table `t` declares CHECK constraints that the EvaluatingCheckDialect evaluates.
 */
final class EvaluatedChecks
{
    /**
     * Rows of the session.
     */
    public readonly ShadowStore $store;

    /**
     * What the tables of the session declare.
     */
    public readonly TableDefinitionRegistry $registry;

    /**
     * Connection that answers the questions the dialect phrases.
     */
    public readonly FakeConnection $connection;

    /**
     * @param list<CheckConstraint> $checks The constraints `t` declares on its column `qty`
     * @param bool $describesRows Whether a refusal describes the row it refuses
     */
    public function __construct(array $checks, private readonly bool $describesRows = false)
    {
        $this->store = new ShadowStore();
        $this->registry = new TableDefinitionRegistry();
        $this->registry->register('t', new TableDefinition(['qty'], [], [], [], [], checkConstraints: $checks));
        $this->connection = new FakeConnection();
    }

    /**
     * Returns the enforcer of the session.
     */
    public function enforcer(): CheckConstraintEnforcer
    {
        return new CheckConstraintEnforcer($this->store, $this->registry, new EvaluatingCheckDialect($this->store, $this->connection, $this->describesRows), $this->connection);
    }

    /**
     * Returns the row checks of one statement of the session.
     */
    public function statement(string $sql = 'SQL'): StatementRowChecks
    {
        return $this->enforcer()->forStatement($sql);
    }
}
