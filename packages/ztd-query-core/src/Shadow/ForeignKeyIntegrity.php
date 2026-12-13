<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Row\RowMatch;

/**
 * Refuses a statement that leaves some child referencing a parent that is not there.
 *
 * This is the check that runs once the cascades have finished, so that a
 * statement whose consequences left the shadow inconsistent is refused rather
 * than read back. A key with a null in it references nothing and is left
 * alone, which is what SQL says a partly-null key means.
 *
 * Only the references the statement leaves dangling count. A reference that
 * was already dangling before it, written while the session did not check
 * foreign keys, does not refuse a statement that has nothing to do with it:
 * a database checks what a statement changes, not every row it holds. A
 * statement that adds another child to the same missing parent does count.
 *
 * @phpstan-import-type RowValue from TableDefinition
 */
final class ForeignKeyIntegrity
{
    /**
     * @param TableDefinitionRegistry $registry Answers what a table declares
     * @param ForeignKeyEnds $ends Answers which parent columns a key points at
     * @param ParentKeyLookup $parents Reports whether a referenced row is there
     * @param RowMatch $rows Finds a row among rows
     */
    public function __construct(
        private readonly TableDefinitionRegistry $registry,
        private readonly ForeignKeyEnds $ends,
        private readonly ParentKeyLookup $parents = new ParentKeyLookup(),
        private readonly RowMatch $rows = new RowMatch(),
    ) {
    }

    /**
     * Refuses the shadow where the statement left a declared constraint broken.
     *
     * @param ShadowStore $store Shadow to check
     * @param string $sql Statement being simulated, for the refusal
     * @param ShadowStore|null $before Shadow as it was before the statement, or null to count every dangling reference
     * @param bool|null $deferred Which keys to check: those declared deferred, the others, or null for every key
     *
     * @throws ForeignKeyViolationException When the statement left a child referencing a row that is not there
     */
    public function assertHolds(ShadowStore $store, string $sql, ?ShadowStore $before = null, ?bool $deferred = null): void
    {
        $dangling = $this->dangling($store, $deferred);
        if ($dangling === []) {
            return;
        }
        $existing = $before !== null ? $this->dangling($before, $deferred) : [];
        foreach ($dangling as $reference => [$count, $childTable, $constraintName, $referencedTable, $referencedColumns, $values]) {
            if ($count > ($existing[$reference][0] ?? 0)) {
                throw ForeignKeyViolationException::of($sql, $childTable, $constraintName, $referencedTable, $referencedColumns, $values);
            }
        }
    }

    /**
     * Counts the children of each constraint that reference a parent that is not there, by the values they reference.
     *
     * @param ShadowStore $store Shadow to look in
     * @param bool|null $deferred Which keys to count: those declared deferred, the others, or null for every key
     *
     * @return array<string, array{int, string, string, string, list<string>, list<RowValue>}> The count, the child table,
     *     the constraint, the parent table, the parent columns and the referenced values, by child table, constraint and
     *     referenced values
     */
    public function dangling(ShadowStore $store, ?bool $deferred = null): array
    {
        $dangling = [];
        foreach ($this->registry->getAll() as $childTable => $definition) {
            foreach ($definition->foreignKeys as $constraintName => $foreignKey) {
                if (!$this->ends->areBalanced($foreignKey) || ($deferred !== null && $foreignKey->deferred !== $deferred)) {
                    continue;
                }
                $referencedColumns = $this->ends->referencedColumns($foreignKey);

                foreach ($store->get($childTable) as $row) {
                    $values = $this->rows->valuesOf($row, $foreignKey->columns);
                    if ($values === null || in_array(null, $values, true)) {
                        continue;
                    }
                    if ($this->parents->exists($store, $foreignKey->referencedTable, $referencedColumns, $values)) {
                        continue;
                    }
                    $reference = serialize([$childTable, $constraintName, $values]);
                    $dangling[$reference] ??= [0, $childTable, $constraintName, $foreignKey->referencedTable, $referencedColumns, $values];
                    $dangling[$reference][0]++;
                }
            }
        }

        return $dangling;
    }
}
