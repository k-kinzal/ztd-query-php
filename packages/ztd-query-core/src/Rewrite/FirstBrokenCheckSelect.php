<?php

declare(strict_types=1);

namespace ZtdQuery\Rewrite;

use ZtdQuery\Schema\CheckConstraint;

/**
 * Phrases the question a CheckConstraintDialect asks: which constraint the database would report first.
 *
 * A constraint is broken by a row for which its condition is false; a condition that is unknown (NULL) keeps the
 * row, so `NOT (condition)` picks exactly the rows that break it. Each row reports the first constraint it breaks
 * in the order the database evaluates them, and the earliest of those across the rows is the one reported.
 *
 * @visibility public
 * @example Ask which of two constraints a table breaks first
 *     (new \ZtdQuery\Rewrite\FirstBrokenCheckSelect())->select('"t"', [1 => new \ZtdQuery\Schema\CheckConstraint('b', 'x < 9'), 0 => new \ZtdQuery\Schema\CheckConstraint('a', 'x > 0')])
 *     // => 'SELECT CASE MIN(CASE WHEN NOT (x < 9) THEN 0 WHEN NOT (x > 0) THEN 1 END) WHEN 0 THEN 1 WHEN 1 THEN 0 END FROM "t"'
 */
final class FirstBrokenCheckSelect
{
    /**
     * Returns a SELECT whose only value is the key of the first constraint a row of the table breaks, or NULL.
     *
     * @param string $table The table, quoted for the dialect
     * @param non-empty-array<int, CheckConstraint> $checks The constraints by key, in the order the database evaluates them
     *
     * @return string The SELECT, not yet rewritten against the session's rows
     */
    public function select(string $table, array $checks): string
    {
        $tests = [];
        $keys = [];
        foreach (array_keys($checks) as $rank => $key) {
            $tests[] = sprintf('WHEN NOT (%s) THEN %d', $checks[$key]->expression, $rank);
            $keys[] = sprintf('WHEN %d THEN %d', $rank, $key);
        }

        return sprintf('SELECT CASE MIN(CASE %s END) %s END FROM %s', implode(' ', $tests), implode(' ', $keys), $table);
    }
}
