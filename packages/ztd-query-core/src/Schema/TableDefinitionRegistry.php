<?php

declare(strict_types=1);

namespace ZtdQuery\Schema;

use LogicException;

/**
 * Stores TableDefinition instances keyed by table name.
 *
 * A name has two levels. A temporary table hides the table of its name, as a MySQL temporary table hides the table
 * of the same name until it is dropped: while it is there, every lookup of the name answers the temporary table, and
 * the table it hides, the definition or the record that the table was dropped, is kept aside. Dropping the temporary
 * table puts it back.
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
     * The tables the session created as temporary tables, which only a statement that drops temporary tables drops,
     * each with what it hides: the definition of the table of its name, and the definition of the table of its name
     * that was dropped, either null when there is none.
     *
     * @var array<string, array{?TableDefinition, ?TableDefinition}>
     */
    private array $temporary = [];

    /**
     * The namespace the registry reads and writes, such as the current database of a MySQL session.
     */
    private ?string $namespace = null;

    /**
     * The tables of the other namespaces, keyed by namespace: the definitions, the removed ones and the temporary ones.
     *
     * @var array<string, array{array<string, TableDefinition>, array<string, TableDefinition>, array<string, array{?TableDefinition, ?TableDefinition}>}>
     */
    private array $namespaces = [];

    /**
     * Register or replace a table definition.
     *
     * A temporary table hides the table of its name, which {@see self::markRemoved()} puts back. Replacing a
     * temporary table with another keeps what the first one hid; replacing it with a table that is not temporary
     * forgets that.
     *
     * @param bool $temporary Whether the table is a temporary table; replacing a definition replaces this as well
     */
    public function register(string $tableName, TableDefinition $definition, bool $temporary = false): void
    {
        if ($temporary) {
            $this->temporary[$tableName] ??= [$this->definitions[$tableName] ?? null, $this->removedDefinitions[$tableName] ?? null];
        } else {
            unset($this->temporary[$tableName]);
        }
        $this->definitions[$tableName] = $definition;
        unset($this->removedDefinitions[$tableName]);
    }

    /**
     * Registers a table that is not temporary under the temporary table of its name, which keeps hiding it.
     *
     * This is what MySQL's CREATE TABLE does when a temporary table has the name: the new table is there once the
     * temporary table is dropped.
     *
     * @throws LogicException When no temporary table has the name
     */
    public function registerHidden(string $tableName, TableDefinition $definition): void
    {
        if (!$this->isTemporary($tableName)) {
            throw new LogicException("No temporary table '{$tableName}' hides a table.");
        }
        $this->temporary[$tableName] = [$definition, null];
    }

    /**
     * Exchanges every temporary table with what it hides; calling it again exchanges them back.
     *
     * While they are exchanged, every lookup of a name answers the table that is not temporary, or nothing when
     * there is none, as a foreign key does: MySQL refers to a table that is not temporary, whatever temporary
     * table hides it. Whether a name is temporary stays as it was.
     */
    public function swapHidden(): void
    {
        foreach ($this->temporary as $tableName => [$hidden, $removed]) {
            $this->temporary[$tableName] = [$this->definitions[$tableName] ?? null, $this->removedDefinitions[$tableName] ?? null];
            unset($this->definitions[$tableName], $this->removedDefinitions[$tableName]);
            if ($hidden !== null) {
                $this->definitions[$tableName] = $hidden;
            }
            if ($removed !== null) {
                $this->removedDefinitions[$tableName] = $removed;
            }
        }
    }

    /**
     * Reports whether a table that is not temporary has the name, whether or not a temporary table hides it.
     */
    public function hasBaseTable(string $tableName): bool
    {
        return $this->isTemporary($tableName) ? $this->temporary[$tableName][0] !== null : $this->has($tableName);
    }

    /**
     * Reports whether the table is registered as a temporary table.
     */
    public function isTemporary(string $tableName): bool
    {
        return array_key_exists($tableName, $this->temporary);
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
     * Remove a registered table, and what a temporary table of the name hides.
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
     * A temporary table is not marked removed: the name is again what the temporary table hid, a table, a table
     * that was dropped, or nothing.
     *
     * @param string $tableName
     */
    public function markRemoved(string $tableName): void
    {
        if ($this->isTemporary($tableName)) {
            [$hidden, $removed] = $this->temporary[$tableName];
            unset($this->temporary[$tableName], $this->definitions[$tableName], $this->removedDefinitions[$tableName]);
            $this->definitions += $hidden === null ? [] : [$tableName => $hidden];
            $this->removedDefinitions += $removed === null ? [] : [$tableName => $removed];

            return;
        }
        $definition = $this->definitions[$tableName] ?? null;
        if ($definition === null) {
            return;
        }

        $this->removedDefinitions[$tableName] = $definition;
        unset($this->definitions[$tableName]);
    }
}
