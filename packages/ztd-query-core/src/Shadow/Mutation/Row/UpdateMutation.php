<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\Mutation\MutationRowIdentity;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\RowChecks;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Applies UPDATE result rows to the shadow store.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class UpdateMutation implements DataMutation, RowCheckedMutation
{
    /**
     * Target table to update.
     *
     * @var string
     */
    private string $tableName;

    /**
     * Primary key columns used to match rows.
     *
     * @var list<string>
     */
    private array $primaryKeys;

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

    private UpdateConflictAction $onConflict;

    /**
     * Keys of the result rows the last apply wrote, or null before it ran.
     *
     * @var list<int>|null
     */
    private ?array $written = null;

    /**
     * Answers whether a row keeps the CHECK constraints of the table, or null when nothing asks.
     */
    private ?RowChecks $checks = null;

    /**
     * @param string $tableName Target table.
     * @param list<string> $primaryKeys Primary key columns.
     * @param TableDefinition|null $tableDefinition Table definition for constraint validation.
     * @param string $sql Original SQL statement for exception messages.
     * @param bool $validateConstraints Whether to validate constraints.
     * @param UpdateConflictAction $onConflict What to do with a row the table would not accept.
     */
    public function __construct(
        string $tableName,
        array $primaryKeys,
        ?TableDefinition $tableDefinition = null,
        string $sql = '',
        bool $validateConstraints = false,
        UpdateConflictAction $onConflict = UpdateConflictAction::Abort,
    ) {
        $this->tableName = $tableName;
        $this->primaryKeys = $primaryKeys;
        $this->tableDefinition = $tableDefinition;
        $this->sql = $sql;
        $this->validateConstraints = $validateConstraints;
        $this->onConflict = $onConflict;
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
     * Each row is checked as it is written, against the table as the rows
     * before it left it; see {@see RowUpdates}.
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $identity = new MutationRowIdentity();
        $updates = [];
        foreach ($rows as $index => $row) {
            $updates[$index] = $identity->extract($row, $this->primaryKeys);
        }

        $this->written = (new RowUpdates(
            $this->tableName,
            $this->primaryKeys,
            $this->validateConstraints ? $this->tableDefinition : null,
            $this->sql,
            $this->onConflict,
            checks: $this->checks,
        ))->apply($store, $updates);
    }

    /**
     * Answers the result rows the statement went on to write.
     *
     * A statement that leaves some rows as they were, as `UPDATE IGNORE`
     * does with one that would repeat a key, neither counts nor returns them.
     *
     * @param array<int, Row> $rows Rows the rewritten statement read back
     *
     * @return array<int, Row> Those of them that were written, under the keys they came under
     */
    public function writtenRows(array $rows): array
    {
        if ($this->written === null) {
            return $rows;
        }

        return array_intersect_key($rows, array_flip($this->written));
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->tableName;
    }

}
