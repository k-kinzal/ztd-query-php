<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation;

use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Schema\RowSet;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\Table\SynchronizeMutation;
use ZtdQuery\Shadow\Row\RowMultiset;
use ZtdQuery\Shadow\Write\ProposalMutation;

/**
 * Derives observable execution metadata from a shadow-state transition.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class MutationImpact
{
    private readonly RowSet $before;
    private readonly RowSet $input;
    private readonly RowSet $after;

    /**
     * @param ShadowMutation $mutation The statement whose effect this reports
     * @param array<int, Row> $before The table as it stood
     * @param array<int, Row> $input The rows the statement was given
     * @param array<int, Row> $after The table as it stands now
     * @param RowMultiset $rows Accounts for rows that repeat
     * @param MutationRowIdentity $identity Takes the carried names back off a row
     */
    public function __construct(
        private readonly ShadowMutation $mutation,
        array $before,
        array $input,
        array $after,
        private readonly RowMultiset $rows = new RowMultiset(),
        private readonly MutationRowIdentity $identity = new MutationRowIdentity(),
    ) {
        $this->before = new RowSet($before);
        $this->input = new RowSet($input);
        $this->after = new RowSet($after);
    }

    /**
     * Affected row count.
     *
     * A mutation whose write policy counts the rows, row by row as its database does, reports that count; otherwise
     * the count is read off the rows the table holds before and after.
     *
     * @param AffectedRowsMode $mode
     * @return int
     */
    public function affectedRowCount(AffectedRowsMode $mode): int
    {
        if ($mode === AffectedRowsMode::None) {
            return 0;
        }
        $counted = $mode === AffectedRowsMode::Changed && $this->mutation instanceof ProposalMutation ? $this->mutation->affectedRows() : null;
        if ($counted !== null) {
            return $counted;
        }
        if ($mode === AffectedRowsMode::Matched && $this->mutation instanceof UpsertMutation) {
            return count($this->mutation->resultRows());
        }
        if ($mode === AffectedRowsMode::Matched && $this->mutation instanceof UpdateMutation) {
            return count($this->mutation->writtenRows($this->input->rows));
        }
        if ($mode === AffectedRowsMode::Changed && $this->mutation instanceof SynchronizeMutation) {
            return $this->mutation->affectedRowCount($this->before->rows, $this->after->rows);
        }

        return max(
            count($this->rows->difference($this->before->rows, $this->after->rows)),
            count($this->rows->difference($this->after->rows, $this->before->rows)),
        );
    }

    /**
     * @return array<int, Row>
     */
    public function returningRows(): array
    {
        if ($this->mutation instanceof UpsertMutation) {
            return $this->identity->stripAll($this->mutation->resultRows());
        }
        if ($this->mutation instanceof UpdateMutation) {
            return $this->identity->stripAll($this->mutation->writtenRows($this->input->rows));
        }
        if ($this->mutation instanceof DeleteMutation) {
            return $this->identity->stripAll($this->input->rows);
        }

        $added = $this->rows->difference($this->after->rows, $this->before->rows);
        if ($added !== []) {
            return $added;
        }

        return [];
    }

    /**
     * Reports whether insert like.
     *
     * @return bool
     */
    public function isInsertLike(): bool
    {
        return $this->mutation instanceof InsertMutation
            || $this->mutation instanceof ReplaceMutation
            || $this->mutation instanceof SynchronizeMutation
            || $this->mutation instanceof UpsertMutation;
    }

    /**
     * Counts the rows the statement wrote with a value of the column that no row of the table had before.
     *
     * An upsert that updates a row writes it with the value it already had, so only the rows it inserted count.
     *
     * @param string $column Column whose values tell the rows apart, such as the one a database numbers
     *
     * @return int The number of rows
     */
    public function newRowCount(string $column): int
    {
        $value = static fn (array $row): ?string => is_int($row[$column] ?? null) || is_string($row[$column] ?? null) ? (string) $row[$column] : null;
        $before = array_map($value, $this->before->rows);

        return count(array_filter(
            $this->returningRows(),
            static fn (array $row): bool => $value($row) !== null && !in_array($value($row), $before, true),
        ));
    }
}
