<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Table;

use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ForeignKeyEnds;
use ZtdQuery\Shadow\ParentKeyLookup;
use ZtdQuery\Shadow\Row\RowMatch;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Refuses an ALTER TABLE whose table would hold rows its new definition does not allow.
 *
 * A database that changes a table copies the rows it already has into the changed one, and the copy is refused
 * the moment a row breaks what the table now declares: a null in a column that has become NOT NULL, or a row
 * repeating another on a key the table now has. The rows are therefore checked one at a time, in the order they
 * are held, each for a null first and then for a repeated key, so that a statement breaking both is refused for
 * whichever the first offending row breaks. A foreign key the statement adds is checked once every row is in,
 * against the rows of the table it points at.
 *
 * Nothing is changed here: the check runs before the new definition is registered, so a refused statement leaves
 * the table as it was.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class AlteredTableRows
{
    /**
     * @param TableDefinitionRegistry $registry Answers what the other tables declare
     * @param string $tableName Table being altered, under the name it has once the statement is done
     * @param string $sql Statement being simulated, for the refusal
     * @param RowMatch $match Reads and compares the values rows carry
     * @param ParentKeyLookup $parents Finds the row a reference points at
     */
    public function __construct(
        private readonly TableDefinitionRegistry $registry,
        private readonly string $tableName,
        private readonly string $sql,
        private readonly RowMatch $match = new RowMatch(),
        private readonly ParentKeyLookup $parents = new ParentKeyLookup(),
    ) {
    }

    /**
     * Refuses rows the altered table would not take.
     *
     * A foreign key the statement adds refers to the table that is not temporary under its name, whatever temporary
     * table hides it.
     *
     * @param TableDefinition|null $before What the table declared before the statement, or null when nothing did
     * @param TableDefinition $after What the table declares once the statement is done
     * @param array<int, Row> $rows Rows the table holds once the statement is done, in the order it holds them
     * @param ShadowStore $store Shadow the other tables' rows are read from
     *
     * @throws NotNullViolationException When a row holds null in a column that cannot hold one
     * @throws DuplicateKeyException When a row repeats another on one of the table's keys
     * @throws ForeignKeyViolationException When a foreign key the statement adds points at no row
     */
    public function assertAccepted(?TableDefinition $before, TableDefinition $after, array $rows, ShadowStore $store): void
    {
        $keys = $after->candidateKeys();
        $copied = [];
        foreach ($rows as $row) {
            $this->assertNoNull($after, $row);
            $conflict = $keys->findConflict($row, $copied);
            if ($conflict !== null) {
                throw new DuplicateKeyException($this->sql, $this->tableName, $conflict->keyName, $conflict->values, true);
            }
            $copied[] = $row;
        }
        $this->registry->swapHidden();
        $store->swapHidden();
        try {
            foreach ($after->foreignKeys as $constraintName => $foreignKey) {
                $previous = $before->foreignKeys[$constraintName] ?? null;
                if ($previous === null || !$this->sameReference($previous, $foreignKey)) {
                    $this->assertReferenced($constraintName, $foreignKey, $rows, $store);
                }
            }
        } finally {
            $this->registry->swapHidden();
            $store->swapHidden();
        }
    }

    /**
     * Refuses a row that holds null in a column the altered table declares NOT NULL.
     *
     * @param TableDefinition $after What the table declares once the statement is done
     * @param Row $row Row the table would hold
     *
     * @throws NotNullViolationException When it does
     */
    public function assertNoNull(TableDefinition $after, array $row): void
    {
        foreach ($after->notNullColumns as $column) {
            if (array_key_exists($column, $row) && $row[$column] === null) {
                throw new NotNullViolationException($this->sql, $this->tableName, $column, $row, true);
            }
        }
    }

    /**
     * Refuses a foreign key that a row of the altered table breaks.
     *
     * A row with a null in the key points at nothing, and breaks nothing. A key that points back at the table
     * itself is checked against the rows the table holds once the statement is done.
     *
     * @param string $constraintName Name of the foreign key
     * @param ForeignKeyDefinition $foreignKey The foreign key
     * @param array<int, Row> $rows Rows the table holds once the statement is done
     * @param ShadowStore $store Shadow the referenced table's rows are read from
     *
     * @throws ForeignKeyViolationException When a row points at no row of the referenced table
     */
    public function assertReferenced(string $constraintName, ForeignKeyDefinition $foreignKey, array $rows, ShadowStore $store): void
    {
        $ends = new ForeignKeyEnds($this->registry);
        if (!$ends->areBalanced($foreignKey)) {
            return;
        }
        $referencedColumns = $ends->referencedColumns($foreignKey);
        $selfReference = strcasecmp($foreignKey->referencedTable, $this->tableName) === 0;
        $parents = new ShadowStore();
        $parents->set($foreignKey->referencedTable, $selfReference ? $rows : $store->get($foreignKey->referencedTable));
        foreach ($rows as $row) {
            $values = $this->match->valuesOf($row, $foreignKey->columns);
            if ($values === null || in_array(null, $values, true)) {
                continue;
            }
            if (!$this->parents->exists($parents, $foreignKey->referencedTable, $referencedColumns, $values)) {
                throw ForeignKeyViolationException::of(
                    $this->sql,
                    $this->tableName,
                    $constraintName,
                    $foreignKey->referencedTable,
                    $referencedColumns,
                    $values,
                );
            }
        }
    }

    /**
     * Reports whether two foreign keys make the same reference, so that the rows already met the one they keep.
     *
     * @param ForeignKeyDefinition $previous The foreign key as the table declared it before
     * @param ForeignKeyDefinition $current The foreign key under the same name once the statement is done
     *
     * @return bool True when both reference the same columns of the same table from the same columns
     */
    public function sameReference(ForeignKeyDefinition $previous, ForeignKeyDefinition $current): bool
    {
        return $previous->columns === $current->columns
            && strcasecmp($previous->referencedTable, $current->referencedTable) === 0
            && $previous->referencedColumns === $current->referencedColumns;
    }
}
