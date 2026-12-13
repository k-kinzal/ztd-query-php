<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Schema\TableDefinition;

/**
 * One table a statement writing to several of them writes to.
 */
final class MultiTableMutationTarget
{
    private string $tableName;
    /** @var list<string> */
    private array $columns;
    /** @var list<string> */
    private array $primaryKeys;

    /**
     * @param array<int, string> $columns
     * @param array<int, string> $primaryKeys
     * @param TableDefinition|null $definition What the table declares, for the constraints an update is checked against
     */
    public function __construct(string $tableName, array $columns, array $primaryKeys, private readonly ?TableDefinition $definition = null)
    {
        $this->tableName = $tableName;
        $this->columns = array_values($columns);
        $this->primaryKeys = array_values($primaryKeys);
    }

    /**
     * Answers what the table declares, or null when nothing describes it.
     *
     * @return TableDefinition|null The definition
     */
    public function definition(): ?TableDefinition
    {
        return $this->definition;
    }

    /**
     * Table name.
     *
     * @return string
     */
    public function tableName(): string
    {
        return $this->tableName;
    }

    /**
     * @return list<string>
     */
    public function columns(): array
    {
        return $this->columns;
    }

    /**
     * @return list<string>
     */
    public function primaryKeys(): array
    {
        return $this->primaryKeys;
    }

    /**
     * @return list<string>
     */
    public function matchColumns(): array
    {
        return $this->primaryKeys !== [] ? $this->primaryKeys : $this->columns;
    }
}
