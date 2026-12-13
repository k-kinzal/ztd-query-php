<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\Mutation\RowCheckedMutation;
use ZtdQuery\Shadow\Mutation\RowChecks;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Applies multi-table UPDATE operation to the shadow store.
 * This mutation handles UPDATE statements that target multiple tables.
 */
final class MultiUpdateMutation implements DataMutation, RowCheckedMutation
{
    /** @var list<MultiTableMutationTarget> */
    private array $targets;

    /**
     * Primary table name (first target table).
     *
     * @var string
     */
    private string $primaryTable;

    /**
     * Answers whether a row keeps the CHECK constraints of its table, or null when nothing asks.
     */
    private ?RowChecks $checks = null;

    /**
     * @param list<MultiTableMutationTarget> $targets
     * @param string $sql Statement being simulated, for the refusal
     * @param UpdateConflictAction $onConflict What to do with a row a table would not accept
     */
    public function __construct(
        array $targets,
        private readonly string $sql = '',
        private readonly UpdateConflictAction $onConflict = UpdateConflictAction::Abort,
    ) {
        $this->targets = $targets;
        $this->primaryTable = ($targets[0] ?? null)?->tableName() ?? '';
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
     * Each table's rows are checked against the constraints it declares as
     * they are written; see {@see RowUpdates}.
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        $codec = new MultiTableMutationRow();
        foreach ($this->targets as $targetIndex => $target) {
            $updates = [];
            foreach ($rows as $row) {
                $values = $codec->values($row, $targetIndex, $target->columns());
                $identity = $codec->identity($row, $targetIndex, $target->primaryKeys());
                if ($values !== null && $identity !== null) {
                    $updates[] = ['row' => $values, 'identity' => $identity];
                }
            }
            (new RowUpdates(
                $target->tableName(),
                $target->primaryKeys(),
                $target->definition(),
                $this->sql,
                $this->onConflict,
                checks: $this->checks,
            ))->apply($store, $updates);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function tableName(): string
    {
        return $this->primaryTable;
    }

    /**
     * Get all target table names.
     *
     * @return array<int, string>
     */
    public function tableNames(): array
    {
        return array_map(
            static fn (MultiTableMutationTarget $target): string => $target->tableName(),
            $this->targets,
        );
    }
}
