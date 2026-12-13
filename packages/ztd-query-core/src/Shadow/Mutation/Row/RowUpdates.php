<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\MissingPrimaryKeyException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\RowChecks;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Writes the rows an UPDATE produced over the rows they were, one at a time, as a database does.
 *
 * MySQL, PostgreSQL and SQLite check a row's constraints as they update it,
 * not once the statement is done: a row that takes a key another row still
 * holds is refused even when that other row would have moved off it later in
 * the same statement. So each row is checked against the table as the rows
 * before it have left it, and excluding the row it replaces, which is found by
 * the key it had rather than the key it has.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class RowUpdates
{
    /**
     * @param string $tableName Table being updated
     * @param list<string> $primaryKeys Columns that identify a row
     * @param TableDefinition|null $definition What the table declares, or null when nothing is checked
     * @param string $sql Statement being simulated, for the refusal
     * @param UpdateConflictAction $action What to do with a row the table would not accept
     * @param RowMatch $match Finds the row an update replaces
     * @param RowChecks|null $checks Answers whether a row keeps the CHECK constraints of the table, or null when nothing asks
     */
    public function __construct(
        private readonly string $tableName,
        private readonly array $primaryKeys,
        private readonly ?TableDefinition $definition,
        private readonly string $sql,
        private readonly UpdateConflictAction $action = UpdateConflictAction::Abort,
        private readonly RowMatch $match = new RowMatch(),
        private readonly ?RowChecks $checks = null,
    ) {
    }

    /**
     * Writes the updates into the store and answers which of them were written.
     *
     * @param ShadowStore $store Shadow the rows are written into
     * @param array<int, array{row: Row, identity: Row}> $updates Each new row with the key it had, in the order the database updates them
     *
     * @return list<int> Keys of the updates that were written
     *
     * @throws DuplicateKeyException When a row would repeat a key another row holds
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws MissingPrimaryKeyException When the table declares no key to find a row by
     * @throws UnsupportedSqlException When the statement asks for a default ZTD cannot work out
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function apply(ShadowStore $store, array $updates): array
    {
        $this->checks?->prepare($this->tableName, array_column($updates, 'row'));
        if ($this->definition === null || $this->primaryKeys === [] || !$store->has($this->tableName)) {
            foreach ($updates as $index => $update) {
                if (!$this->keepsChecks($update['row'])) {
                    unset($updates[$index]);
                }
            }
            $store->updateIdentified($this->tableName, array_values($updates), $this->primaryKeys);

            return array_keys($updates);
        }

        $original = array_values($store->get($this->tableName));
        $rows = $original;
        $live = array_fill_keys(array_keys($rows), true);
        $taken = [];
        $written = [];
        foreach ($updates as $index => $update) {
            $position = $this->match->positionOfSameKey($original, $update['identity'], $this->primaryKeys, $taken);
            if ($position === null) {
                continue;
            }
            $taken[] = $position;
            if (!isset($live[$position])) {
                continue;
            }
            $others = array_diff_key(array_intersect_key($rows, $live), [$position => true]);
            $displaced = $this->admit($update['row'], $others);
            if ($displaced === null) {
                continue;
            }
            foreach ($displaced as $gone) {
                unset($live[$gone]);
            }
            $rows[$position] = $update['row'];
            $written[] = $index;
        }
        $store->set($this->tableName, array_values(array_intersect_key($rows, $live)));

        return $written;
    }

    /**
     * Decides what becomes of one updated row, given the rows it has to live beside.
     *
     * @param Row $row Row the update produced
     * @param array<int, Row> $others Every other row the table holds at that moment, by position
     *
     * @return list<int>|null Positions of the rows the row displaces, or null when the row is left as it was
     *
     * @throws DuplicateKeyException When the row would repeat a key and the statement refuses it
     * @throws NotNullViolationException When the row would leave null where none is allowed and the statement refuses it
     * @throws UnsupportedSqlException When the statement asks for a column default in place of the null
     * @throws SimulationException When the row breaks a CHECK constraint
     */
    public function admit(array $row, array $others): ?array
    {
        $constraints = new RowConstraints($this->definition, $this->tableName, $this->sql);
        $nullColumn = $this->action === UpdateConflictAction::IgnoreDuplicates ? null : $constraints->nullColumn($row);
        if ($nullColumn !== null) {
            if ($this->action === UpdateConflictAction::Ignore) {
                return null;
            }
            if ($this->action === UpdateConflictAction::Replace && isset($this->definition?->columnDefaults[$nullColumn])) {
                throw new UnsupportedSqlException($this->sql, 'UPDATE OR REPLACE writing the default of a NOT NULL column');
            }

            throw new NotNullViolationException($this->sql, $this->tableName, $nullColumn, $row);
        }
        if (!$this->keepsChecks($row)) {
            return null;
        }

        $keys = $this->definition?->candidateKeys();
        $conflict = $keys?->findConflict($row, $others);
        if ($keys === null || $conflict === null) {
            return [];
        }

        return match ($this->action) {
            UpdateConflictAction::Abort => throw new DuplicateKeyException($this->sql, $this->tableName, $conflict->keyName, $conflict->values),
            UpdateConflictAction::Ignore, UpdateConflictAction::IgnoreDuplicates => null,
            UpdateConflictAction::Replace => $this->displaced($row, $others),
        };
    }

    /**
     * Answers whether a row keeps the CHECK constraints of the table, which the database checks after its NOT NULL
     * columns and before its keys. A row that breaks one is refused, unless the statement leaves such a row as it was
     * (MySQL `UPDATE IGNORE`, SQLite `UPDATE OR IGNORE`).
     *
     * @param Row $row Row the update produced
     *
     * @return bool False when the row breaks one and the statement leaves the row as it was
     *
     * @throws SimulationException When the row breaks a CHECK constraint and the statement refuses it
     */
    public function keepsChecks(array $row): bool
    {
        $refusal = $this->checks?->refusal($this->tableName, $row);
        if ($refusal === null) {
            return true;
        }

        return match ($this->action) {
            UpdateConflictAction::Ignore, UpdateConflictAction::IgnoreDuplicates => false,
            UpdateConflictAction::Abort, UpdateConflictAction::Replace => throw $refusal,
        };
    }

    /**
     * Answers every row a row collides with on any key, which `OR REPLACE` deletes.
     *
     * @param Row $row Row the update produced
     * @param array<int, Row> $others Every other row the table holds at that moment, by position
     *
     * @return list<int> Positions of the rows it collides with
     */
    public function displaced(array $row, array $others): array
    {
        $keys = $this->definition?->candidateKeys();
        $displaced = [];
        while (($conflict = $keys?->findConflict($row, $others)) !== null) {
            $displaced[] = $conflict->rowIndex;
            unset($others[$conflict->rowIndex]);
        }

        return $displaced;
    }
}
