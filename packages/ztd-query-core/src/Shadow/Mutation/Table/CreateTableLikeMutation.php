<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use Closure;
use RuntimeException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Applies CREATE TABLE ... LIKE ... operation to the virtual schema.
 * This mutation copies the TableDefinition from an existing table to a new table.
 *
 * A temporary copy hides the table of its name until it is dropped, and only another temporary table of the name
 * stops it from being created. A copy that is not temporary is refused only for another table that is not
 * temporary; created under a temporary table of its name, it stays hidden.
 */
final class CreateTableLikeMutation implements ShadowMutation
{
    private string $tableName;
    private string $sourceTableName;
    private TableDefinitionRegistry $registry;
    private bool $ifNotExists;
    /** @var (Closure(TableDefinition): TableDefinition)|null */
    private ?Closure $copy;
    private bool $temporary;

    /**
     * Binds the instance to what it will work from.
     *
     * @param string $tableName
     * @param string $sourceTableName
     * @param TableDefinitionRegistry $registry
     * @param bool $ifNotExists
     * @param (Closure(TableDefinition): TableDefinition)|null $copy Turns the definition of the source table into
     *        the definition of the new one, for a dialect that does not copy everything; null copies it as it is
     * @param bool $temporary Whether the statement creates a temporary table; a copy of a temporary table is not
     *        one unless the statement says so
     */
    public function __construct(
        string $tableName,
        string $sourceTableName,
        TableDefinitionRegistry $registry,
        bool $ifNotExists = false,
        ?Closure $copy = null,
        bool $temporary = false
    ) {
        $this->tableName = $tableName;
        $this->sourceTableName = $sourceTableName;
        $this->registry = $registry;
        $this->ifNotExists = $ifNotExists;
        $this->copy = $copy;
        $this->temporary = $temporary;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RuntimeException When the table being copied from is not one anything has described
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        if ($this->temporary ? $this->registry->isTemporary($this->tableName) : $this->registry->hasBaseTable($this->tableName)) {
            if ($this->ifNotExists) {
                return;
            }
            throw new RuntimeException("Table '{$this->tableName}' already exists.");
        }

        $sourceDefinition = $this->registry->get($this->sourceTableName);
        if ($sourceDefinition === null) {
            throw new RuntimeException("Source table '{$this->sourceTableName}' does not exist.");
        }
        $definition = $this->copy === null ? $sourceDefinition : ($this->copy)($sourceDefinition);

        if (!$this->temporary && $this->registry->isTemporary($this->tableName)) {
            $this->registry->registerHidden($this->tableName, $definition);
            $store->setHidden($this->tableName, []);

            return;
        }
        if ($this->temporary) {
            $store->hide($this->tableName);
        }
        $this->registry->register($this->tableName, $definition, $this->temporary);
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
