<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use ZtdQuery\Exception\MissingPrimaryKeyException;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Row\RowMatch;

/**
 * Holds in-memory shadow rows for tables.
 *
 * @phpstan-import-type Row from TableDefinition
 *
 * @visibility public
 *
 * @example Snapshot and restore fixture rows
 *     $store = new \ZtdQuery\Shadow\ShadowStore();
 *     $store->set('users', [['id' => 1, 'name' => 'Alice']]);
 *     $snapshot = $store->snapshot();
 *     $store->update('users', [['id' => 1, 'name' => 'Bob']], ['id']);
 *     $store->get('users') // => [['id' => 1, 'name' => 'Bob']]
 *     $store->restore($snapshot);
 *     $store->get('users') // => [['id' => 1, 'name' => 'Alice']]
 */
class ShadowStore
{
    /**
     * @param RowMatch $match Decides when a stored row is the row a caller means
     */
    public function __construct(private readonly RowMatch $match = new RowMatch())
    {
    }

    /**
     * Shadow rows keyed by table name.
     *
     * @var array<string, RowSet>
     */
    private array $fixtures = [];

    /**
     * Tables explicitly initialized as fixtures or virtual schema entries.
     *
     * @var array<string, string>
     */
    private array $initializedTables = [];

    /**
     * The namespace the store reads and writes, such as the current database of a MySQL session.
     */
    private ?string $namespace = null;

    /**
     * The tables of the other namespaces, keyed by namespace.
     *
     * @var array<string, array{array<string, RowSet>, array<string, string>}>
     */
    private array $namespaces = [];

    /**
     * Replaces every shadow row of a table.
     *
     * The caller's row keys and values are retained unchanged.
     *
     * @param array<int, Row> $rows Rows the table now has, in order
     */
    public function set(string $tableName, array $rows): void
    {
        $this->fixtures[$tableName] = new RowSet($rows);
        $this->initializedTables[$tableName] = $tableName;
    }

    /**
     * Get all shadow rows for a table.
     *
     * @return array<int, Row>
     */
    public function get(string $tableName): array
    {
        return ($this->fixtures[$tableName] ?? new RowSet())->rows;
    }

    /**
     * Whether the store contains a shadow entry for a table, including an
     * intentionally empty table.
     */
    public function has(string $tableName): bool
    {
        return array_key_exists($tableName, $this->fixtures);
    }

    /**
     * Return the typed presence state for a shadow table.
     */
    public function state(string $tableName): ShadowTableState
    {
        if (!$this->has($tableName)) {
            return ShadowTableState::Missing;
        }

        if (isset($this->initializedTables[$tableName])) {
            return ShadowTableState::Initialized;
        }

        return ShadowTableState::Materialized;
    }

    /**
     * Get all stored shadow tables.
     *
     * @return array<string, array<int, Row>>
     */
    public function getAll(): array
    {
        $tables = [];
        foreach ($this->fixtures as $name => $snapshot) {
            $tables[$name] = $snapshot->rows;
        }

        return $tables;
    }

    /**
     * Remove all shadow data, in every namespace.
     */
    public function clear(): void
    {
        $this->fixtures = [];
        $this->initializedTables = [];
        $this->namespaces = [];
    }

    /**
     * Makes the tables of a namespace the ones the store reads and writes.
     *
     * Tables are named within a namespace, so tables of the same name in two namespaces are distinct, as tables of
     * the same name in two MySQL databases are. The tables of the other namespaces are kept. The store starts in
     * the null namespace.
     *
     * @example Keep the tables of two databases apart
     *     $store = new \ZtdQuery\Shadow\ShadowStore();
     *     $store->useNamespace('a');
     *     $store->set('users', [['id' => 1]]);
     *     $store->useNamespace('b');
     *     $store->get('users') // => []
     *     $store->useNamespace('a');
     *     $store->get('users') // => [['id' => 1]]
     */
    public function useNamespace(?string $namespace): void
    {
        if ($namespace === $this->namespace) {
            return;
        }
        $this->namespaces[(string) $this->namespace] = [$this->fixtures, $this->initializedTables];
        [$this->fixtures, $this->initializedTables] = $this->namespaces[(string) $namespace] ?? [[], []];
        unset($this->namespaces[(string) $namespace]);
        $this->namespace = $namespace;
    }

    /**
     * Returns the namespace the store reads and writes.
     */
    public function namespace(): ?string
    {
        return $this->namespace;
    }

    /**
     * Get all stored shadow tables of a namespace, which need not be the one the store reads and writes.
     *
     * @return array<string, array<int, Row>>
     */
    public function getAllIn(?string $namespace): array
    {
        if ($namespace === $this->namespace) {
            return $this->getAll();
        }
        $tables = [];
        foreach ($this->namespaces[(string) $namespace][0] ?? [] as $name => $rows) {
            $tables[$name] = $rows->rows;
        }

        return $tables;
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
     * The store keeps reading and writing the namespace it reads and writes now.
     *
     * @param self $snapshot
     */
    public function restore(self $snapshot): void
    {
        $namespaces = $snapshot->namespaces;
        $namespaces[(string) $snapshot->namespace] = [$snapshot->fixtures, $snapshot->initializedTables];
        [$this->fixtures, $this->initializedTables] = $namespaces[(string) $this->namespace] ?? [[], []];
        unset($namespaces[(string) $this->namespace]);
        $this->namespaces = $namespaces;
    }

    /**
     * Ensure a table key exists in the store.
     */
    public function ensure(string $tableName): void
    {
        if (!array_key_exists($tableName, $this->fixtures)) {
            $this->fixtures[$tableName] = new RowSet();
        }
        $this->initializedTables[$tableName] = $tableName;
    }

    /**
     * Remove both rows and explicit table context from the store.
     */
    public function remove(string $tableName): void
    {
        unset($this->fixtures[$tableName], $this->initializedTables[$tableName]);
    }

    /**
     * Append rows to a table shadow set.
     *
     * @param array<int, Row> $rows
     */
    public function insert(string $tableName, array $rows): void
    {
        $current = $this->get($tableName);
        $this->fixtures[$tableName] = new RowSet(array_merge($current, $rows));
    }

    /**
     * Delete rows from the shadow set.
     *
     * Each deleted row removes one stored row with the same key, or, for a table without one, with the same
     * values, so that of rows the key cannot tell apart, as many are removed as were deleted.
     *
     * @param array<int, Row> $deletedRows
     * @param array<int, string> $primaryKeys
     */
    public function delete(string $tableName, array $deletedRows, array $primaryKeys = []): void
    {
        if (!isset($this->fixtures[$tableName])) {
            return;
        }

        $currentRows = $this->fixtures[$tableName]->rows;
        $deleted = [];
        foreach ($deletedRows as $deletedRow) {
            $keys = $primaryKeys === [] ? array_keys($deletedRow) : array_values($primaryKeys);
            $position = $this->match->positionOfSameKey($currentRows, $deletedRow, $keys, $deleted);
            if ($position !== null) {
                $deleted[] = $position;
            }
        }

        $this->fixtures[$tableName] = new RowSet(array_values(array_diff_key($currentRows, array_flip($deleted))));
    }

    /**
     * Update rows matched by primary keys.
     *
     * @param array<int, Row> $updatedRows
     * @param array<int, string> $primaryKeys
     *
     * @throws MissingPrimaryKeyException When the table declares no key to identify a row by
     */
    public function update(string $tableName, array $updatedRows, array $primaryKeys): void
    {
        if (!isset($this->fixtures[$tableName])) {
            return;
        }

        if ($primaryKeys === []) {
            throw new MissingPrimaryKeyException($tableName);
        }

        $currentRows = $this->fixtures[$tableName]->rows;

        foreach ($updatedRows as $updatedRow) {
            foreach ($currentRows as &$currentRow) {
                if ($this->match->identifies($currentRow, $updatedRow, $primaryKeys)) {
                    $currentRow = $updatedRow;
                    break;
                }
            }
        }
        unset($currentRow);
        $this->fixtures[$tableName] = new RowSet($currentRows);
    }

    /**
     * Writes each new row over the row its old key points at.
     *
     * The old keys are looked up among the rows as they were before any of
     * the updates, and each row is replaced at most once: an update that moves
     * a row onto a key another row had must not be taken for that other row
     * by an update later in the list.
     *
     * @param list<array{row: Row, identity: Row}> $updates
     * @param array<int, string> $primaryKeys
     *
     * @throws MissingPrimaryKeyException When the table declares no key to identify a row by
     */
    public function updateIdentified(string $tableName, array $updates, array $primaryKeys): void
    {
        if (!isset($this->fixtures[$tableName])) {
            return;
        }
        if ($primaryKeys === []) {
            throw new MissingPrimaryKeyException($tableName);
        }

        $originalRows = $this->fixtures[$tableName]->rows;
        $currentRows = $originalRows;
        $taken = [];
        foreach ($updates as $update) {
            $position = $this->match->positionOfSameKey($originalRows, $update['identity'], array_values($primaryKeys), $taken);
            if ($position !== null) {
                $taken[] = $position;
                $currentRows[$position] = $update['row'];
            }
        }
        $this->fixtures[$tableName] = new RowSet($currentRows);
    }
}
