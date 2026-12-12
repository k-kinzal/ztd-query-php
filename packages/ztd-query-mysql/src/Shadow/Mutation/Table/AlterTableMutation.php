<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Mutation\Table;

use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Replaces a table's definition and rows with those an ALTER TABLE leaves.
 *
 * The rows are those {@see self::resultSelect()} returns: the table's rows, read before the change, as the changed
 * table holds them.
 */
final class AlterTableMutation implements ShadowMutation
{
    /**
     * Binds the table before and after the change, its new definition and the SELECT of its new rows.
     */
    public function __construct(
        private readonly string $sql,
        private readonly string $sourceTable,
        private readonly string $targetTable,
        private readonly TableDefinition $definition,
        private readonly TableDefinitionRegistry $registry,
        private readonly string $resultSelect,
    ) {
    }

    /**
     * @throws TableAlreadyExistsException When the table is renamed to a table that exists.
     * {@inheritDoc}
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        if (strcasecmp($this->sourceTable, $this->targetTable) !== 0 && $this->registry->has($this->targetTable)) {
            throw new TableAlreadyExistsException($this->sql, $this->targetTable);
        }
        $this->registry->markRemoved($this->sourceTable);
        $this->registry->register($this->targetTable, $this->definition);
        if ($this->sourceTable !== $this->targetTable) {
            $store->remove($this->sourceTable);
        }
        $store->set($this->targetTable, $rows);
    }

    /**
     * Returns the SELECT of the rows the table holds after the change.
     */
    public function resultSelect(): string
    {
        return $this->resultSelect;
    }

    /**
     * Returns the table the statement alters, by its name before the change.
     */
    public function tableName(): string
    {
        return $this->sourceTable;
    }
}
