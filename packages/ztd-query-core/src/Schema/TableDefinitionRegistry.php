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
     * The namespace the registry reads and writes, such as the current database of a MySQL session.
     */
    private ?string $namespace = null;

    /**
     * The tables of the other namespaces, keyed by namespace: the definitions, the removed ones and the temporary ones.
     *
     * @var array<string, array{array<string, TableDefinition>, array<string, TableDefinition>, array<string, true>}>
     */
    private array $namespaces = [];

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
     * Remove all registered tables, in every namespace.
     */
    public function clear(): void
    {
        $this->definitions = [];
        $this->removedDefinitions = [];
        $this->temporary = [];
        $this->namespaces = [];
    }

    /**
     * Makes the tables of a namespace the ones the registry reads and writes.
     *
     * Tables are named within a namespace, so tables of the same name in two namespaces are distinct, as tables of
     * the same name in two MySQL databases are. The tables of the other namespaces are kept. The registry starts
     * in the null namespace.
     */
    public function useNamespace(?string $namespace): void
    {
        if ($namespace === $this->namespace) {
            return;
        }
        $this->namespaces[(string) $this->namespace] = [$this->definitions, $this->removedDefinitions, $this->temporary];
        [$this->definitions, $this->removedDefinitions, $this->temporary] = $this->namespaces[(string) $namespace] ?? [[], [], []];
        unset($this->namespaces[(string) $namespace]);
        $this->namespace = $namespace;
    }

    /**
     * Returns the namespace the registry reads and writes.
     */
    public function namespace(): ?string
    {
        return $this->namespace;
    }

    /**
     * Get all registered tables of a namespace, which need not be the one the registry reads and writes.
     *
     * @return array<string, TableDefinition>
     */
    public function getAllIn(?string $namespace): array
    {
        return $namespace === $this->namespace ? $this->definitions : ($this->namespaces[(string) $namespace][0] ?? []);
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
     * Restore the tables of every namespace as the snapshot holds them.
     *
     * The registry keeps reading and writing the namespace it reads and writes now.
     *
     * @param self $snapshot
     */
    public function restore(self $snapshot): void
    {
        $namespaces = $snapshot->namespaces;
        $namespaces[(string) $snapshot->namespace] = [$snapshot->definitions, $snapshot->removedDefinitions, $snapshot->temporary];
        [$this->definitions, $this->removedDefinitions, $this->temporary] = $namespaces[(string) $this->namespace] ?? [[], [], []];
        unset($namespaces[(string) $this->namespace]);
        $this->namespaces = $namespaces;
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
