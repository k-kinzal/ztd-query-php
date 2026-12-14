<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow;

use Closure;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\DataMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;

/**
 * Carries what a statement did outward through the constraints that declare it.
 *
 * A write to a parent table does not stop at that table: a key declared
 * ON DELETE CASCADE takes the children with it, and those children may
 * themselves be parents. What happened is therefore followed outward until
 * nothing more follows, and only then is the result checked for the references
 * it has left dangling.
 *
 * A session that does not check foreign keys does none of this: its writes
 * leave references dangling, and nothing a key declares is carried out.
 *
 * Inside a transaction, a key declared deferred is not checked at each
 * statement: the transaction may leave it dangling for a while, and only the
 * commit refuses what is still dangling then. What a key declares ON DELETE
 * or ON UPDATE is still carried out at once.
 *
 * A key refers to tables that are not temporary, so a temporary table that
 * hides a parent or a child is out of sight while keys are followed: the key
 * reads and writes the table it hides.
 *
 * @phpstan-import-type Row from TableDefinition
 */
final class ReferentialIntegrityEnforcer
{
    /**
     * @param TableDefinitionRegistry $registry Answers what a table declares
     * @param (Closure(): bool)|null $enforced Answers whether the session checks foreign keys now, or null when it always does
     * @param (Closure(): bool)|null $deferring Answers whether a key declared deferred waits for the commit now, which it
     *     does inside a transaction, or null when it never does
     */
    public function __construct(
        private readonly TableDefinitionRegistry $registry,
        private readonly ?Closure $enforced = null,
        private readonly ?Closure $deferring = null,
    ) {
    }

    /**
     * Applies every consequence of a statement, and refuses one it cannot.
     *
     * @param ShadowStore $before Shadow as it was
     * @param ShadowStore $after Shadow as it became, written back in place
     * @param ShadowMutation $mutation Statement that was simulated
     * @param array<int, Row> $resultRows Rows the rewritten statement read back
     * @param string $sql Statement being simulated, for the refusal
     *
     * @throws ForeignKeyViolationException When a constraint forbids the statement or is left broken
     */
    public function synchronize(
        ShadowStore $before,
        ShadowStore $after,
        ShadowMutation $mutation,
        array $resultRows,
        string $sql,
    ): void {
        if (!$mutation instanceof DataMutation || !$this->declaresForeignKeys()) {
            return;
        }
        if ($this->enforced !== null && !($this->enforced)()) {
            return;
        }

        $deferring = $this->deferring !== null && ($this->deferring)();
        $ends = new ForeignKeyEnds($this->registry);
        $cascade = new ForeignKeyCascade($ends, deferring: $deferring);

        $this->swapHidden($before, $after);
        try {
            $pending = (new TableTransitions($this->registry))->of($before, $after, $mutation, $resultRows);
            while ($pending !== []) {
                $parent = array_shift($pending);
                foreach ($this->registry->getAll() as $childTable => $childDefinition) {
                    foreach ($childDefinition->foreignKeys as $constraintName => $foreignKey) {
                        if (strcasecmp($foreignKey->referencedTable, $parent->table) !== 0) {
                            continue;
                        }
                        $child = $cascade->of($after, $childTable, $constraintName, $foreignKey, $parent, $sql);
                        if ($child !== null) {
                            $pending[] = $child;
                        }
                    }
                }
            }

            (new ForeignKeyIntegrity($this->registry, $ends))->assertHolds($after, $sql, $before, $deferring ? false : null);
        } finally {
            $this->swapHidden($before, $after);
        }
    }

    /**
     * Exchanges the temporary tables with the tables they hide, in the definitions and in both shadows, or exchanges
     * them back.
     *
     * A foreign key refers to tables that are not temporary: MySQL accepts none on a temporary table, and a
     * temporary table that hides a parent or a child leaves the key referring to the table it hides. While they are
     * exchanged, the temporary tables are out of sight, and a write to one changes no row a key sees.
     *
     * @param ShadowStore $before Shadow as it was
     * @param ShadowStore $after Shadow as it became
     */
    public function swapHidden(ShadowStore $before, ShadowStore $after): void
    {
        $this->registry->swapHidden();
        $after->swapHidden();
        if ($before !== $after) {
            $before->swapHidden();
        }
    }

    /**
     * Refuses to commit a transaction that leaves a key declared deferred dangling.
     *
     * Only what the transaction left dangling counts: a reference that was
     * already dangling when it began was not the transaction's doing.
     *
     * @param ShadowStore $start Shadow as it was when the transaction began
     * @param ShadowStore $store Shadow as the transaction leaves it
     * @param string $sql Statement that commits, for the refusal
     *
     * @throws ForeignKeyViolationException When a key declared deferred is left dangling
     */
    public function assertDeferredHold(ShadowStore $start, ShadowStore $store, string $sql): void
    {
        if (!$this->declaresForeignKeys() || ($this->enforced !== null && !($this->enforced)())) {
            return;
        }

        $this->swapHidden($start, $store);
        try {
            (new ForeignKeyIntegrity($this->registry, new ForeignKeyEnds($this->registry)))->assertHolds($store, $sql, $start, true);
        } finally {
            $this->swapHidden($start, $store);
        }
    }

    /**
     * Reports whether any table declares a foreign key, so that nothing is asked of a session where none could apply.
     *
     * A table a temporary table hides counts, and a temporary table does not, since keys see the tables that are not
     * temporary.
     */
    public function declaresForeignKeys(): bool
    {
        $this->registry->swapHidden();
        try {
            foreach ($this->registry->getAll() as $definition) {
                if ($definition->foreignKeys !== []) {
                    return true;
                }
            }

            return false;
        } finally {
            $this->registry->swapHidden();
        }
    }
}
