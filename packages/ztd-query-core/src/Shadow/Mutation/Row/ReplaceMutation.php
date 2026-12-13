<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\RowChecks;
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
     * @param string $tableName Target table.
     * @param array<int, string> $primaryKeys Primary key columns.
     * @param CandidateKeySet|null $candidateKeys Candidate keys used for conflict detection.
     */
    public function __construct(string $tableName, array $primaryKeys = [], ?CandidateKeySet $candidateKeys = null)
    {
        $this->tableName = $tableName;
        $this->candidateKeys = $candidateKeys ?? CandidateKeySet::fromSchema($primaryKeys);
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
     * A row that breaks a CHECK constraint is refused before it deletes anything, as the database checks it before
     * it looks for the rows it replaces.
     *
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $existingRows = $store->get($this->tableName);
        $this->checks?->prepare($this->tableName, $rows);

        foreach ($rows as $row) {
            $refusal = $this->checks?->refusal($this->tableName, $row);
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
