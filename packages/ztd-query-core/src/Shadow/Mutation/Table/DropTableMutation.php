<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use ZtdQuery\Exception\SchemaNotFoundException;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Applies DROP TABLE operation to the virtual schema.
 * This mutation marks a table as removed from the virtual schema and clears its rows.
 *
 * A statement that drops only temporary tables (MySQL's DROP TEMPORARY TABLE) treats a table that is not temporary
 * as one that does not exist. A temporary table is dropped before the table it hides, which is then there again with
 * its definition and rows; a temporary table that hid nothing leaves nothing behind.
 */
final class DropTableMutation implements ShadowMutation
{
    private string $tableName;
    private TableDefinitionRegistry $registry;
    private string $sourceSql;
    private bool $ifExists;
    private bool $temporary;

    /**
     * Binds the instance to what it will work from.
     *
     * @param string $tableName
     * @param TableDefinitionRegistry $registry
     * @param string $sourceSql
     * @param bool $ifExists
     * @param bool $temporary Whether the statement drops only a temporary table
     */
    public function __construct(
        string $tableName,
        TableDefinitionRegistry $registry,
        string $sourceSql,
        bool $ifExists = false,
        bool $temporary = false
    ) {
        $this->tableName = $tableName;
        $this->registry = $registry;
        $this->sourceSql = $sourceSql;
        $this->ifExists = $ifExists;
        $this->temporary = $temporary;
    }

    /**
     * {@inheritDoc}
     *
     * @throws SchemaNotFoundException When the table is not there and the statement did not allow for that
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        if ($this->temporary ? !$this->registry->isTemporary($this->tableName) : !$this->registry->has($this->tableName)) {
            if ($this->ifExists) {
                return;
            }
            throw new SchemaNotFoundException($this->sourceSql, $this->tableName);
        }

        if ($this->registry->isTemporary($this->tableName)) {
            $this->registry->markRemoved($this->tableName);
            $store->reveal($this->tableName);

            return;
        }
        $this->registry->markRemoved($this->tableName);
        $store->remove($this->tableName);
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }
}
