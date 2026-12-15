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
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposalMutation;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * Applies REPLACE INTO operation to the shadow store.
 *
 * REPLACE deletes the rows a row collides with and inserts the row, one row after another, so a later row of the
 * statement replaces an earlier one it collides with. Each row is first judged by the mutation's
 * {@see WritePolicy}; without one, a NULL in a NOT NULL column is refused and the count is read off the table.
 */
final class ReplaceMutation implements DataMutation, RowCheckedMutation, ProposalMutation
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

    private WritePolicy $policy;

    /**
     * The rows the last apply affected, as the policy counts them, or null when it does not count.
     */
    private ?int $affectedRows = null;

    /**
     * @param string $tableName Target table.
     * @param array<int, string> $primaryKeys Primary key columns.
     * @param CandidateKeySet|null $candidateKeys Candidate keys used for conflict detection.
     * @param TableDefinition|null $tableDefinition Table whose NOT NULL columns a row is checked against, or null to check none.
     * @param string $sql Original SQL statement for exception messages.
     * @param list<string> $omittedColumns NOT NULL columns without a default that the statement leaves out or writes DEFAULT to; a NULL in one is refused as omitted, after the NULLs the statement writes. Read only for rows applied without saying where their values come from.
     * @param WritePolicy|null $policy Decides each row, or null to refuse a NULL in a NOT NULL column.
     */
    public function __construct(
        string $tableName,
        array $primaryKeys = [],
        ?CandidateKeySet $candidateKeys = null,
        ?TableDefinition $tableDefinition = null,
        string $sql = '',
        private readonly array $omittedColumns = [],
        ?WritePolicy $policy = null,
    ) {
        $this->tableName = $tableName;
        $this->candidateKeys = $candidateKeys ?? CandidateKeySet::fromSchema($primaryKeys);
        $this->policy = $policy ?? WritePolicy::requiring(new NotNullRequirement($tableDefinition, $tableName, $sql));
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
     * Each row is proposed as the statement gives it, except the columns it leaves out ({@see self::__construct()}).
     *
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $this->applyProposals($store, array_map(fn (array $row): ProposedRow => ProposedRow::omitting($row, $this->omittedColumns), array_values($rows)));
    }

    /**
     * {@inheritDoc}
     *
     * A row the policy refuses, then one that breaks a CHECK constraint, is refused before it deletes anything, as
     * the database checks it before it looks for the rows it replaces.
     *
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function applyProposals(ShadowStore $store, array $proposals): void
    {
        $existingRows = $store->get($this->tableName);
        $this->checks?->prepare($this->tableName, ProposedRow::valuesOf($proposals));
        $counting = $this->policy->counting();
        $affected = 0;

        foreach ($proposals as $proposal) {
            $row = $proposal->values;
            $refusal = $this->policy->refusal($proposal) ?? $this->checks?->refusal($this->tableName, $row);
            if ($refusal !== null) {
                throw $refusal;
            }
            $affected += $counting?->replaced($row, $existingRows) ?? 0;
            while (($conflict = $this->candidateKeys->findConflict($row, $existingRows)) !== null) {
                unset($existingRows[$conflict->rowIndex]);
            }
            $existingRows[] = $row;
        }

        $store->set($this->tableName, array_values($existingRows));
        $this->affectedRows = $counting === null ? null : $affected;
    }

    /**
     * {@inheritDoc}
     */
    public function affectedRows(): ?int
    {
        return $this->affectedRows;
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }
}
