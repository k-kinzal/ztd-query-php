<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\Key\CandidateKeyConflict;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\ConflictSearch;
use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\RowChecks;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\NotNullRequirement;
use ZtdQuery\Shadow\Write\ProposalMutation;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * Applies INSERT result rows to the shadow store.
 *
 * Each row is first judged by the mutation's {@see WritePolicy}. Without one, a NULL in a NOT NULL column is
 * refused when the mutation validates constraints, and the count is read off the table.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class InsertMutation implements DataMutation, RowCheckedMutation, ProposalMutation
{
    /**
     * Target table to insert into.
     *
     * @var string
     */
    private string $tableName;

    /**
     * Whether to ignore duplicate key errors.
     *
     * @var bool
     */
    private bool $ignore;

    /**
     * Table definition for constraint validation.
     *
     * @var TableDefinition|null
     */
    private ?TableDefinition $tableDefinition;

    /**
     * Original SQL statement for exception messages.
     *
     * @var string
     */
    private string $sql;

    /**
     * Whether constraint validation is enabled.
     *
     * @var bool
     */
    private bool $validateConstraints;

    private CandidateKeySet $candidateKeys;

    private ?UpsertExpression $conflictPredicate;

    private ConflictSearch $conflicts;

    private WritePolicy $policy;

    /**
     * The rows the last apply affected, as the policy counts them, or null when it does not count.
     */
    private ?int $affectedRows = null;

    /**
     * Answers whether a row keeps the CHECK constraints of the table, or null when nothing asks.
     */
    private ?RowChecks $checks = null;

    /**
     * @param string $tableName Target table.
     * @param array<int, string> $primaryKeys Primary key columns.
     * @param bool $ignore Whether to ignore duplicates (INSERT IGNORE).
     * @param TableDefinition|null $tableDefinition Table definition for constraint validation.
     * @param string $sql Original SQL statement for exception messages.
     * @param bool $validateConstraints Whether to validate constraints.
     * @param CandidateKeySet|null $candidateKeys Candidate keys used for duplicate detection.
     * @param UpsertExpression|null $conflictPredicate Condition that controls candidate-key eligibility.
     * @param bool $leavesOutBrokenRows Whether a row that breaks a constraint the statement checks is left out instead of refused (MySQL IGNORE, SQLite OR IGNORE).
     * @param list<string> $omittedColumns NOT NULL columns without a default that the statement leaves out or writes DEFAULT to; a NULL in one is refused as omitted, after the NULLs the statement writes. Read only for rows applied without saying where their values come from.
     * @param WritePolicy|null $policy Decides each row, or null to refuse a NULL in a NOT NULL column when constraints are validated.
     */
    public function __construct(
        string $tableName,
        array $primaryKeys = [],
        bool $ignore = false,
        ?TableDefinition $tableDefinition = null,
        string $sql = '',
        bool $validateConstraints = false,
        ?CandidateKeySet $candidateKeys = null,
        ?UpsertExpression $conflictPredicate = null,
        private readonly bool $leavesOutBrokenRows = false,
        private readonly array $omittedColumns = [],
        ?WritePolicy $policy = null,
    ) {
        $this->tableName = $tableName;
        $this->ignore = $ignore;
        $this->tableDefinition = $tableDefinition;
        $this->sql = $sql;
        $this->validateConstraints = $validateConstraints;
        $this->candidateKeys = $candidateKeys ?? CandidateKeySet::fromSchema($primaryKeys);
        $this->conflictPredicate = $conflictPredicate;
        $this->conflicts = new ConflictSearch($this->candidateKeys, $this->conflictPredicate, $this->tableName);
        $this->policy = $policy ?? ($validateConstraints
            ? WritePolicy::requiring(new NotNullRequirement($tableDefinition, $tableName, $sql))
            : new WritePolicy());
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
     * @throws DuplicateKeyException When a row would collide with one already there on a candidate key
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $this->applyProposals($store, array_map(fn (array $row): ProposedRow => ProposedRow::omitting($row, $this->omittedColumns), array_values($rows)));
    }

    /**
     * {@inheritDoc}
     *
     * A row that collides only on a key the statement does not ignore, as
     * `ON CONFLICT (id) DO NOTHING` ignores only `id`, is still refused.
     * Each row is checked as the database checks it: the requirements of the
     * policy, such as its NOT NULL columns,
     * then its CHECK constraints, even when it then collides on a key the
     * statement ignores, then its keys. A statement that leaves out the rows
     * it would refuse, as MySQL `INSERT IGNORE` and SQLite `INSERT OR IGNORE`
     * do, writes the rows before and after such a row.
     *
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws DuplicateKeyException When a row would collide with one already there on a candidate key
     * @throws SimulationException When a row breaks a CHECK constraint
     */
    public function applyProposals(ShadowStore $store, array $proposals): void
    {
        $existingRows = $store->get($this->tableName);
        $filteredRows = [];
        $this->checks?->prepare($this->tableName, ProposedRow::valuesOf($proposals));
        $counting = $this->policy->counting();
        $affected = 0;

        foreach ($proposals as $proposal) {
            $row = $proposal->values;
            $conflict = $this->conflicts->of($row, $existingRows);
            $refusal = $this->refusal($proposal, $conflict, $existingRows);
            if ($refusal !== null && !$this->leavesOutBrokenRows) {
                throw $refusal;
            }
            if ($refusal !== null || ($conflict !== null && $this->ignore)) {
                continue;
            }

            $filteredRows[] = $row;
            $existingRows[] = $row;
            $affected += $counting?->inserted($row) ?? 0;
        }

        $store->insert($this->tableName, $filteredRows);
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
     * Answers why the table would not take a row, in the order the database checks: the requirements of the policy,
     * its CHECK constraints, then its keys. A collision on a key the statement ignores is not a refusal.
     *
     * @param ProposedRow $proposal Row that would be written, with where its values come from
     * @param CandidateKeyConflict|null $conflict Where the row collides on a key the statement names, or null when it does not
     * @param array<int, Row> $existingRows Rows the table holds before it
     *
     * @return SimulationException|null The refusal, or null when the table takes the row or the statement ignores its collision
     */
    public function refusal(ProposedRow $proposal, ?CandidateKeyConflict $conflict, array $existingRows): ?SimulationException
    {
        $row = $proposal->values;
        $refusal = $this->policy->refusal($proposal) ?? $this->checks?->refusal($this->tableName, $row);
        if ($refusal !== null) {
            return $refusal;
        }

        if ($conflict !== null) {
            if ($this->ignore || !$this->validateConstraints) {
                return null;
            }

            return new DuplicateKeyException($this->sql, $this->tableName, $conflict->keyName, $conflict->values);
        }

        $repeated = $this->validateConstraints
            ? $this->tableDefinition?->candidateKeys()->findConflict($row, $existingRows)
            : null;

        return $repeated === null ? null : new DuplicateKeyException($this->sql, $this->tableName, $repeated->keyName, $repeated->values);
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }

}
