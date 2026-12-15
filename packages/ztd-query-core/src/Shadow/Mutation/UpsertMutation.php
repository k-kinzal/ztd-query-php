<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation;

use ZtdQuery\Exception\Constraint\RowAffectedTwiceException;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\Write\ProposalMutation;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * Applies INSERT ... ON DUPLICATE KEY UPDATE (UPSERT) to the shadow store.
 *
 * With a {@see WritePolicy}, each proposed row is judged by the policy before its conflict is looked for, and the
 * policy counts the rows; without one, a proposed row is refused for a NULL in a NOT NULL column unless the
 * statement ignores errors, and the count is read off the table.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class UpsertMutation implements DataMutation, RowCheckedMutation, ProposalMutation
{
    /**
     * Target table to upsert into.
     *
     * @var string
     */
    private string $tableName;

    /**
     * Primary key columns for duplicate detection.
     *
     * @var array<int, string>
     */
    private array $primaryKeys;

    /**
     * Columns to update on duplicate.
     *
     * @var array<int, string>
     */
    private array $updateColumns;

    /**
     * Parsed values to use for update on duplicate.
     *
     * @var array<string, UpsertExpression|null>
     */
    private array $updateValues;

    private CandidateKeySet $candidateKeys;

    private ?UpsertExpression $updatePredicate;

    private ?UpsertExpression $conflictPredicate;

    private bool $databaseEvaluated;

    /** @var array<string, string> */
    private array $updateSqlValues;

    private ?string $updateSqlPredicate;

    private RowSet $resultRows;

    /**
     * The rows the last apply affected, as the policy counts them, or null when it does not count.
     */
    private ?int $affectedRows = null;

    private ConflictSearch $conflicts;

    private UpsertUpdate $update;

    /**
     * Answers whether a row keeps the CHECK constraints of the table, or null when nothing asks.
     */
    private ?RowChecks $checks = null;

    /**
     * @param string $tableName Target table.
     * @param array<int, string> $primaryKeys Primary key columns.
     * @param array<int, string> $updateColumns Columns to update on duplicate.
     * @param array<string, UpsertExpression|null> $updateValues Values to use for update on duplicate.
     * @param CandidateKeySet|null $candidateKeys Candidate keys used for conflict detection.
     * @param UpsertExpression|null $updatePredicate Condition that controls the conflict update.
     * @param array<string, string> $updateSqlValues Raw expressions used only for database-evaluation diagnostics.
     * @param TableDefinition|null $tableDefinition What the table declares, for the constraints a written row is checked against.
     * @param string $sql Statement being simulated, for the refusal.
     * @param bool $ignore Whether an update that would repeat a key leaves the row as it was (MySQL INSERT IGNORE).
     * @param bool $touchesEachRowOnce Whether a row the statement already inserted or updated may not be updated again (PostgreSQL).
     * @param bool $leavesOutBrokenProposals Whether a proposed row that breaks a NOT NULL or CHECK constraint, or repeats a key the conflict is not found by, is left out instead of refused (SQLite `INSERT OR IGNORE`).
     * @param WritePolicy|null $policy Decides each proposed row and counts the rows, or null to check the NOT NULL columns of a proposed row unless the statement ignores errors.
     */
    public function __construct(
        string $tableName,
        array $primaryKeys,
        array $updateColumns = [],
        array $updateValues = [],
        ?CandidateKeySet $candidateKeys = null,
        ?UpsertExpression $updatePredicate = null,
        bool $databaseEvaluated = false,
        array $updateSqlValues = [],
        ?string $updateSqlPredicate = null,
        ?UpsertExpression $conflictPredicate = null,
        private readonly ?TableDefinition $tableDefinition = null,
        private readonly string $sql = '',
        private readonly bool $ignore = false,
        private readonly bool $touchesEachRowOnce = false,
        private readonly bool $leavesOutBrokenProposals = false,
        private readonly ?WritePolicy $policy = null,
    ) {
        $this->resultRows = new RowSet();
        $this->tableName = $tableName;
        $this->primaryKeys = $primaryKeys;
        $this->updateColumns = $updateColumns;
        $this->updateValues = $updateValues;
        $this->updateSqlValues = $updateSqlValues;
        $this->updateSqlPredicate = $updateSqlPredicate;
        $this->candidateKeys = $candidateKeys ?? CandidateKeySet::fromSchema($primaryKeys);
        $this->updatePredicate = $updatePredicate;
        $this->databaseEvaluated = $databaseEvaluated;
        $this->conflictPredicate = $conflictPredicate;
        $this->conflicts = new ConflictSearch($this->candidateKeys, $this->conflictPredicate, $this->tableName);
        $this->update = new UpsertUpdate(
            $this->tableName,
            $this->primaryKeys,
            $this->updateColumns,
            $this->updateValues,
            $this->updateSqlValues,
            $this->updateSqlPredicate,
            $this->updatePredicate,
            $this->databaseEvaluated,
        );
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
     * Rows are written one at a time, as a database writes them. A row that
     * conflicts on nothing the statement names is inserted, so it must not
     * leave null where none is allowed nor repeat any key of the table; a row
     * that does conflict updates the row it conflicts with, which must then
     * not repeat a key any other row holds. The row the statement proposes is
     * checked against the CHECK constraints before its conflict is looked
     * for, as the database checks it, and the row an update produces is
     * checked again. MySQL `INSERT IGNORE` leaves out a proposed row that
     * breaks a CHECK constraint and leaves a row as it was when its update
     * would break one; SQLite `INSERT OR IGNORE` leaves out a proposed row
     * that breaks a constraint but still refuses an update that does.
     *
     * @throws SimulationException When a proposed or updated row breaks a CHECK constraint
     * @throws UnsupportedSqlException When an assignment is written in a way ZTD cannot work out
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws DuplicateKeyException When a row would repeat a key another row holds
     * @throws RowAffectedTwiceException When a row would be updated after this statement already wrote it, where that is refused
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $this->applyProposals($store, array_map(static fn (array $row): ProposedRow => new ProposedRow($row), array_values($rows)));
    }

    /**
     * {@inheritDoc}
     *
     * Each proposed row is applied as {@see self::apply()} applies a row, after the policy judges it: a row it refuses is
     * refused, or left out where the statement leaves out the rows it would refuse.
     *
     * @throws SimulationException When a proposed or updated row breaks a CHECK constraint
     * @throws UnsupportedSqlException When an assignment is written in a way ZTD cannot work out
     * @throws NotNullViolationException When a row would leave null in a column that takes none
     * @throws DuplicateKeyException When a row would repeat a key another row holds
     * @throws RowAffectedTwiceException When a row would be updated after this statement already wrote it, where that is refused
     */
    public function applyProposals(ShadowStore $store, array $proposals): void
    {
        $existingRows = $store->get($this->tableName);
        $changedRows = [];
        $resultRows = [];
        $affected = 0;
        $this->resultRows = new RowSet();
        $constraints = new RowConstraints($this->ignore ? null : $this->tableDefinition, $this->tableName, $this->sql);
        $proposed = $this->policy === null ? $constraints : new RowConstraints(null, $this->tableName, $this->sql);
        $this->prepareChecks(ProposedRow::valuesOf($proposals));
        foreach ($proposals as $proposal) {
            $row = $proposal->values;
            $incomingRow = $this->update->incomingRow($row);
            if (!$this->keepsPolicy($proposal) || !$this->admitsProposal($incomingRow, $existingRows, $proposed)) {
                continue;
            }
            $conflict = $this->conflicts->of($incomingRow, $existingRows);
            if ($conflict === null) {
                $this->assertNoRepeatedKey($incomingRow, $existingRows);
                $existingRows[] = $incomingRow;
                $changedRows[array_key_last($existingRows)] = true;
                $resultRows[] = $incomingRow;
                $this->resultRows = new RowSet($resultRows);
                $affected += $this->policy?->counting()?->inserted($incomingRow) ?? 0;
                continue;
            }

            $index = $conflict->rowIndex;
            $changedEarlier = ($changedRows[$index] ?? false) === true;
            if ($changedEarlier && $this->touchesEachRowOnce) {
                throw new RowAffectedTwiceException($this->sql, $this->tableName);
            }
            $updatedRow = $this->updatedRow($row, $existingRows, $index, $incomingRow, $changedEarlier, $constraints);
            if ($updatedRow === null) {
                continue;
            }
            $affected += $this->policy?->counting()?->updated($existingRows[$index], $updatedRow) ?? 0;
            $existingRows[$index] = $updatedRow;
            $changedRows[$index] = true;
            $resultRows[] = $existingRows[$index];
            $this->resultRows = new RowSet($resultRows);
        }

        $store->set($this->tableName, $existingRows);
        $this->affectedRows = $this->policy?->counting() === null ? null : $affected;
    }

    /**
     * Returns the row the update of the row a proposed row conflicts with produces, or null when the update does not
     * apply or the statement leaves the row as it was.
     *
     * @param Row $row Row as it arrived, carrying what the database worked out
     * @param array<int, Row> $existingRows Rows the table holds
     * @param int $index Position of the row the proposed row conflicts with
     * @param Row $incomingRow Row the statement proposes
     * @param bool $changedEarlier Whether the statement already wrote the row it conflicts with
     * @param RowConstraints $constraints Constraints the updated row is checked against
     *
     * @return Row|null
     *
     * @throws SimulationException When the updated row breaks a CHECK constraint
     * @throws UnsupportedSqlException When an assignment is written in a way ZTD cannot work out
     * @throws NotNullViolationException When the updated row would leave null in a column that takes none
     * @throws DuplicateKeyException When the updated row would repeat a key another row holds
     */
    public function updatedRow(array $row, array $existingRows, int $index, array $incomingRow, bool $changedEarlier, RowConstraints $constraints): ?array
    {
        if (!$this->update->applies($row, $existingRows[$index], $incomingRow, $changedEarlier)) {
            return null;
        }
        $updatedRow = $this->update->of($row, $existingRows[$index], $incomingRow, $changedEarlier);
        $constraints->assertNoNullWhereNoneIsAllowed($updatedRow);
        $others = $existingRows;
        unset($others[$index]);
        if (!$this->keepsChecks($updatedRow, $this->ignore) || ($this->ignore && $this->tableDefinition?->candidateKeys()->findConflict($updatedRow, $others) !== null)) {
            return null;
        }
        $this->assertNoRepeatedKey($updatedRow, $others);

        return $updatedRow;
    }

    /**
     * Answers whether the policy admits a proposed row: it does without a policy, and it leaves out a row it refuses
     * where the statement leaves out the rows it would refuse.
     *
     * @throws SimulationException When the policy refuses the row and the statement refuses it
     */
    public function keepsPolicy(ProposedRow $proposal): bool
    {
        $refusal = $this->policy?->refusal($proposal);
        if ($refusal !== null && !$this->leavesOutBrokenProposals) {
            throw $refusal;
        }

        return $refusal === null;
    }

    /**
     * {@inheritDoc}
     */
    public function affectedRows(): ?int
    {
        return $this->affectedRows;
    }

    /**
     * Asks about every row the statement proposes together, before any of them is written.
     *
     * @param array<int, Row> $rows Rows as they arrived, carrying what the database worked out
     */
    public function prepareChecks(array $rows): void
    {
        if ($this->checks === null) {
            return;
        }
        $incomingRows = [];
        foreach ($rows as $row) {
            $incomingRows[] = $this->update->incomingRow($row);
        }
        $this->checks->prepare($this->tableName, $incomingRows);
    }

    /**
     * Answers whether a proposed row goes on to look for its conflict, checking it as the database does: its NOT NULL
     * columns, its CHECK constraints, and, under SQLite `OR IGNORE`, a key the conflict is not found by.
     *
     * @param Row $row Row the statement proposes
     * @param array<int, Row> $existingRows Rows the table holds before it
     * @param RowConstraints $constraints Constraints the row is checked against
     *
     * @return bool False when the row breaks one and the statement leaves it out
     *
     * @throws NotNullViolationException When the row would leave null in a column that takes none and the statement refuses it
     * @throws SimulationException When the row breaks a CHECK constraint and the statement refuses it
     */
    public function admitsProposal(array $row, array $existingRows, RowConstraints $constraints): bool
    {
        if ($constraints->nullColumn($row) !== null && $this->leavesOutBrokenProposals) {
            return false;
        }
        $constraints->assertNoNullWhereNoneIsAllowed($row);
        if (!$this->keepsChecks($row, $this->ignore || $this->leavesOutBrokenProposals)) {
            return false;
        }

        return !$this->leavesOutBrokenProposals
            || $this->conflicts->of($row, $existingRows) !== null
            || $this->tableDefinition?->candidateKeys()->findConflict($row, $existingRows) === null;
    }

    /**
     * Answers whether a row keeps the CHECK constraints of the table, which the database checks after its NOT NULL
     * columns and before its keys.
     *
     * @param Row $row Row that would be written
     * @param bool $leavesOut Whether the statement leaves out a row that breaks one instead of refusing it
     *
     * @return bool False when the row breaks one and the statement leaves it out
     *
     * @throws SimulationException When the row breaks a CHECK constraint and the statement refuses it
     */
    public function keepsChecks(array $row, bool $leavesOut): bool
    {
        $refusal = $this->checks?->refusal($this->tableName, $row);
        if ($refusal !== null && !$leavesOut) {
            throw $refusal;
        }

        return $refusal === null;
    }

    /**
     * Refuses a row that would repeat any key of the table another row holds.
     *
     * @param Row $row Row that would be written
     * @param array<int, Row> $otherRows Every other row the table holds
     *
     * @throws DuplicateKeyException When the row repeats one of the table's keys
     */
    public function assertNoRepeatedKey(array $row, array $otherRows): void
    {
        $conflict = $this->tableDefinition?->candidateKeys()->findConflict($row, $otherRows);
        if ($conflict !== null) {
            throw new DuplicateKeyException($this->sql, $this->tableName, $conflict->keyName, $conflict->values);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }

    /**
     * @return list<Row>
     */
    public function resultRows(): array
    {
        return array_values($this->resultRows->rows);
    }
}
