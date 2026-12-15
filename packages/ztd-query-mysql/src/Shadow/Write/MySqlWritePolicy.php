<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Shadow\Write;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\RowCounting;
use ZtdQuery\Shadow\Write\RowRequirement;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * The rules MySQL decides the rows an INSERT, REPLACE or INSERT ... ON DUPLICATE KEY UPDATE writes by.
 *
 * A row that still holds NULL in a NOT NULL column, after the result select writes the implicit defaults
 * {@see ImplicitDefaults} says MySQL writes, is refused ({@see MySqlNotNullRequirement}); with IGNORE no such row is
 * left. The rows are counted as {@see MySqlRowCounting} says MySQL counts them.
 *
 * @visibility ZtdQuery\Platform\MySql
 *
 * @example A policy that requires nothing counts an inserted row once
 *     (new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlWritePolicy([], new \ZtdQuery\Platform\MySql\Shadow\Write\MySqlRowCounting(new \ZtdQuery\Schema\TableDefinition(['id'], [], ['id'], ['id'], []))))->counting()->inserted(['id' => 1]) // => 1
 */
final class MySqlWritePolicy implements WritePolicy
{
    /**
     * Composes the rules.
     *
     * @param list<RowRequirement> $requirements Judge a row, in order
     */
    public function __construct(
        private readonly array $requirements,
        private readonly RowCounting $counting,
    ) {
    }

    /**
     * Returns the policy of a write to a table, or null when the table's definition is not known.
     */
    public static function of(TableDefinitionRegistry $registry, string $tableName, ?TableDefinition $definition, string $sql, bool $ignore): ?self
    {
        if ($definition === null) {
            return null;
        }
        $requirements = $ignore ? [] : [new MySqlNotNullRequirement($definition, $tableName, $sql)];

        return new self($requirements, new MySqlRowCounting($definition, self::referenced($registry, $tableName)));
    }

    /**
     * Answers whether a foreign key of a table the session knows, the table itself included, references the table.
     */
    public static function referenced(TableDefinitionRegistry $registry, string $tableName): bool
    {
        foreach ($registry->getAll() as $definition) {
            foreach ($definition->foreignKeys as $foreignKey) {
                if (strcasecmp($foreignKey->referencedTable, $tableName) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns the first refusal a requirement gives the row, or null when it keeps every requirement.
     */
    public function refusal(ProposedRow $row): ?SimulationException
    {
        foreach ($this->requirements as $requirement) {
            $refusal = $requirement->refusal($row);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Returns how MySQL counts the rows of the write.
     */
    public function counting(): RowCounting
    {
        return $this->counting;
    }
}
