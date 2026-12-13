<?php

declare(strict_types=1);

namespace ZtdQuery\Schema;

/**
 * Stores TableDefinition instances keyed by table name.
 */
final class TableDefinitionRegistry
{
    /**
     * @var array<string, TableDefinition>
     */
    private array $definitions = [];

    /** @var array<string, TableDefinition> */
    private array $removedDefinitions = [];

    /**
     * The tables the session created as temporary tables, which only a statement that drops temporary tables drops.
     *
     * @var array<string, true>
     */
    private array $temporary = [];

    /**
     * Register or replace a table definition.
     *
     * @param bool $temporary Whether the table is a temporary table; replacing a definition replaces this as well
     */
    public function register(string $tableName, TableDefinition $definition, bool $temporary = false): void
    {
        $this->definitions[$tableName] = $definition;
        unset($this->removedDefinitions[$tableName]);
        if ($temporary) {
            $this->temporary[$tableName] = true;
        } else {
            unset($this->temporary[$tableName]);
        }
    }

    /**
     * Reports whether the table is registered as a temporary table.
     */
    public function isTemporary(string $tableName): bool
    {
        return isset($this->temporary[$tableName]);
    }

    /**
     * Return a table definition when present.
     */
    public function get(string $tableName): ?TableDefinition
    {
        return $this->definitions[$tableName] ?? null;
    }

    /**
     * Check whether a table is registered.
     */
    public function has(string $tableName): bool
    {
        return isset($this->definitions[$tableName]);
    }

    /**
     * Return all registered table definitions.
     *
     * @return array<string, TableDefinition>
     */
    public function getAll(): array
    {
        return $this->definitions;
    }

    /**
     * @return array<string, TableDefinition>
     */
    public function getAllRemoved(): array
    {
        return $this->removedDefinitions;
    }

    /**
     * Reports whether removed.
     *
     * @param string $tableName
     * @return bool
     */
    public function isRemoved(string $tableName): bool
    {
        return isset($this->removedDefinitions[$tableName]);
    }

    /**
     * Check whether at least one table is registered.
     */
    public function hasAnyTables(): bool
    {
        return $this->definitions !== [];
    }

    /**
     * Remove all registered tables.
     */
    public function clear(): void
    {
        $this->definitions = [];
        $this->removedDefinitions = [];
        $this->temporary = [];
    }

    /**
     * Snapshot.
     *
     * @return self
     */
    public function snapshot(): self
    {
        return clone $this;
    }

    /**
     * Restore.
     *
     * @param self $snapshot
     */
    public function restore(self $snapshot): void
    {
        $this->definitions = $snapshot->definitions;
        $this->removedDefinitions = $snapshot->removedDefinitions;
        $this->temporary = $snapshot->temporary;
    }

    /**
     * Remove a registered table.
     */
    public function unregister(string $tableName): void
    {
        unset($this->definitions[$tableName]);
        unset($this->removedDefinitions[$tableName]);
        unset($this->temporary[$tableName]);
    }

    /**
     * Mark removed.
     *
     * @param string $tableName
     */
    public function markRemoved(string $tableName): void
    {
        $definition = $this->definitions[$tableName] ?? null;
        if ($definition === null) {
            return;
        }

        $this->removedDefinitions[$tableName] = $definition;
        unset($this->definitions[$tableName]);
        unset($this->temporary[$tableName]);
    }
}
