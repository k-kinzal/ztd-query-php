<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance;

/**
 * Renders the rows of a generated write, each given as the SQL of its values.
 */
final class RowsSql
{
    /**
     * Returns the rows as a list of VALUES tuples.
     *
     * @param list<list<string>> $rows
     */
    public static function tuples(array $rows): string
    {
        return implode(', ', array_map(static fn (array $row): string => '(' . implode(', ', $row) . ')', $rows));
    }

    /**
     * Returns the rows as a query: one SELECT for each, joined by UNION ALL.
     *
     * @param list<list<string>> $rows
     */
    public static function selected(array $rows): string
    {
        return implode(' UNION ALL ', array_map(static fn (array $row): string => 'SELECT ' . implode(', ', $row), $rows));
    }
}
