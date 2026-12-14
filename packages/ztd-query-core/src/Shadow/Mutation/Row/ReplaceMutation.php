<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\RowChecks;
use ZtdQuery\Shadow\Mutation\RowConstraints;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Applies REPLACE INTO operation to the shadow store.
 * REPLACE deletes the existing row and inserts the new one.
 */
final class ReplaceMutation implements DataMutation, RowCheckedMutation
{
    /**
     * Target table to replace into.
     *
     * @var string
     */
    private string $tableName;

    private CandidateKeySet $candidateKeys;

    /**
     * Answers whether a row keeps the CHECK constraints of the table, or null when nothing asks.
     */
    private ?RowChecks $checks = null;

    /**
     * Refuses a row that leaves null in a column the table will not take one in.
     */
    private RowConstraints $constraints;

    /**
     * @param string $tableName Target table.
     * @param array<int, string> $primaryKeys Primary key columns.
     * @param CandidateKeySet|null $candidateKeys Candidate keys used for conflict detection.
     * @param TableDefinition|null $tableDefinition Table whose NOT NULL columns a row is checked against, or null to check none.
     * @param string $sql Original SQL statement for exception messages.
     * @param list<string> $omittedColumns NOT NULL columns without a default that the statement leaves out or writes DEFAULT to; a NULL in one is refused as omitted, after the NULLs the statement writes.
     */
    public function __construct(
        string $tableName,
        array $primaryKeys = [],
        ?CandidateKeySet $candidateKeys = null,
        ?TableDefinition $tableDefinition = null,
        string $sql = '',
        private readonly array $omittedColumns = [],
    ) {
        $this->tableName = $tableName;
        $this->candidateKeys = $candidateKeys ?? CandidateKeySet::fromSchema($primaryKeys);
        $this->constraints = new RowConstraints($tableDefinition, $tableName, $sql);
    }

    /**
     * {@inheritDoc}
     */
    public function checkRowsWith(RowChecks $checks): void
    {
        $this->checks = $checks;
    }

    /**
     * {@inheritDoc}
     *
     * A row that leaves null in a NOT NULL column, then one that breaks a CHECK constraint, is refused before it
     * deletes anything, as the database checks it before it looks for the rows it replaces.
     *
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $existingRows = $store->get($this->tableName);
        $this->checks?->prepare($this->tableName, $rows);

        foreach ($rows as $row) {
            $refusal = $this->constraints->nullRefusal($row, $this->omittedColumns)
                ?? $this->checks?->refusal($this->tableName, $row);
            if ($refusal !== null) {
                throw $refusal;
            }
            while (($conflict = $this->candidateKeys->findConflict($row, $existingRows)) !== null) {
                unset($existingRows[$conflict->rowIndex]);
            }
        }

        $store->set($this->tableName, array_values($existingRows));
        $store->insert($this->tableName, $rows);
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }
}
