<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

/**
 * Applies CREATE TABLE operation to the virtual schema.
 * This mutation registers a new table in the TableDefinitionRegistry.
 *
 * A created table starts empty. Rows the shadow holds under the name from
 * writes to a table nothing declared are not the new table's rows, so they are
 * cleared; rows a caller set up as the table's fixture are kept.
 */
final class CreateTableMutation implements ShadowMutation
{
    private string $tableName;
    private ?TableDefinition $definition;
    private TableDefinitionRegistry $registry;
    private string $sourceSql;
    private bool $ifNotExists;
    private bool $temporary;

    /**
     * @param string $tableName The name of the table to create.
     * @param TableDefinition|null $definition The parsed table definition.
     * @param TableDefinitionRegistry $registry The registry to register the table.
     * @param string $sourceSql The source statement supplied by the database package.
     * @param bool $ifNotExists Whether to skip if table exists.
     * @param bool $temporary Whether the statement creates a temporary table.
     */
    public function __construct(
        string $tableName,
        ?TableDefinition $definition,
        TableDefinitionRegistry $registry,
        string $sourceSql,
        bool $ifNotExists = false,
        bool $temporary = false
    ) {
        $this->tableName = $tableName;
        $this->definition = $definition;
        $this->registry = $registry;
        $this->sourceSql = $sourceSql;
        $this->ifNotExists = $ifNotExists;
        $this->temporary = $temporary;
    }

    /**
     * {@inheritDoc}
     *
     * @throws TableAlreadyExistsException When the table is already there and the statement did not allow for that
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        if ($this->registry->has($this->tableName)) {
            if ($this->ifNotExists) {
                return;
            }
            throw new TableAlreadyExistsException($this->sourceSql, $this->tableName);
        }

        if ($this->definition !== null) {
            $this->registry->register($this->tableName, $this->definition, $this->temporary);
        }

        if ($store->state($this->tableName) === ShadowTableState::Materialized) {
            $store->set($this->tableName, []);
        }
        $store->ensure($this->tableName);
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }
}
