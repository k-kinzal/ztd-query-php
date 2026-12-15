<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Exception\SimulationException;

/**
 * The rules of a database that decide whether a row a write proposes is written, and how the rows it affects are
 * counted.
 *
 * A mutation hands each row a write proposes to the policy before it looks for key collisions: the requirements
 * judge the row in order, and the first refusal is the one the row gets. A policy without a {@see RowCounting}
 * leaves the count to be read off the table before and after.
 *
 * The values themselves are the database's: a rule that decides a value, such as MySQL writing a column's implicit
 * default in place of a NULL, is rendered into the result select, because the statement evaluates other values, its
 * keys and its assignments, from it. The rules here are plain objects over {@see ProposedRow}s, so a dialect states
 * them as a composition and each is tested alone, without a database.
 *
 * @example A policy that refuses NULL in a NOT NULL column
 *     \ZtdQuery\Shadow\Write\WritePolicy::requiring(new \ZtdQuery\Shadow\Write\NotNullRequirement(new \ZtdQuery\Schema\TableDefinition(['id'], [], ['id'], ['id'], []), 't', 'INSERT INTO t VALUES (NULL)'))->refusal(new \ZtdQuery\Shadow\Write\ProposedRow(['id' => null])) !== null // => true
 */
final class WritePolicy
{
    /**
     * Composes the rules.
     *
     * @param list<RowRequirement> $requirements Judge a row, in order
     * @param RowCounting|null $counting Counts the rows a write affects, or null to read the count off the table
     */
    public function __construct(
        private readonly array $requirements = [],
        private readonly ?RowCounting $counting = null,
    ) {
    }

    /**
     * Returns a policy of requirements alone.
     *
     * @example
     *     \ZtdQuery\Shadow\Write\WritePolicy::requiring()->refusal(new \ZtdQuery\Shadow\Write\ProposedRow(['id' => null])) // => null
     */
    public static function requiring(RowRequirement ...$requirements): self
    {
        return new self(array_values($requirements));
    }

    /**
     * Returns the first refusal a requirement gives the row, or null when it keeps every requirement.
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\WritePolicy())->refusal(new \ZtdQuery\Shadow\Write\ProposedRow(['id' => null])) // => null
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
     * Returns how the database counts the rows a write affects, or null when the count is read off the table.
     *
     * @example
     *     (new \ZtdQuery\Shadow\Write\WritePolicy())->counting() // => null
     */
    public function counting(): ?RowCounting
    {
        return $this->counting;
    }
}
