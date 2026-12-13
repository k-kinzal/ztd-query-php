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
 * @phpstan-import-type Row from TableDefinition
 */
final class ReferentialIntegrityEnforcer
{
    /**
     * @param TableDefinitionRegistry $registry Answers what a table declares
     * @param (Closure(): bool)|null $enforced Answers whether the session checks foreign keys now, or null when it always does
     */
    public function __construct(
        private readonly TableDefinitionRegistry $registry,
        private readonly ?Closure $enforced = null,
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

        $ends = new ForeignKeyEnds($this->registry);
        $cascade = new ForeignKeyCascade($ends);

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

        (new ForeignKeyIntegrity($this->registry, $ends))->assertHolds($after, $sql, $before);
    }

    /**
     * Reports whether any table declares a foreign key, so that nothing is asked of a session where none could apply.
     */
    public function declaresForeignKeys(): bool
    {
        foreach ($this->registry->getAll() as $definition) {
            if ($definition->foreignKeys !== []) {
                return true;
            }
        }

        return false;
    }
}
