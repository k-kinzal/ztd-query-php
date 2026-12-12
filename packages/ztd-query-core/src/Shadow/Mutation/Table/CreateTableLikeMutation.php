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
 */
final class CreateTableLikeMutation implements ShadowMutation
{
    private string $tableName;
    private string $sourceTableName;
    private TableDefinitionRegistry $registry;
    private bool $ifNotExists;
    /** @var (Closure(TableDefinition): TableDefinition)|null */
    private ?Closure $copy;

    /**
     * Binds the instance to what it will work from.
     *
     * @param string $tableName
     * @param string $sourceTableName
     * @param TableDefinitionRegistry $registry
     * @param bool $ifNotExists
     * @param (Closure(TableDefinition): TableDefinition)|null $copy Turns the definition of the source table into
     *        the definition of the new one, for a dialect that does not copy everything; null copies it as it is
     */
    public function __construct(
        string $tableName,
        string $sourceTableName,
        TableDefinitionRegistry $registry,
        bool $ifNotExists = false,
        ?Closure $copy = null
    ) {
        $this->tableName = $tableName;
        $this->sourceTableName = $sourceTableName;
        $this->registry = $registry;
        $this->ifNotExists = $ifNotExists;
        $this->copy = $copy;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RuntimeException When the table being copied from is not one anything has described
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        if ($this->registry->has($this->tableName)) {
            if ($this->ifNotExists) {
                return;
            }
            throw new RuntimeException("Table '{$this->tableName}' already exists.");
        }

        $sourceDefinition = $this->registry->get($this->sourceTableName);
        if ($sourceDefinition === null) {
            throw new RuntimeException("Source table '{$this->sourceTableName}' does not exist.");
        }

        $this->registry->register($this->tableName, $this->copy === null ? $sourceDefinition : ($this->copy)($sourceDefinition));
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
