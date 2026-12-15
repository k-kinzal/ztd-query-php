<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Write;

use ZtdQuery\Exception\SimulationException;

/**
 * The rules a database decides the rows of a write by: whether a row a write proposes is written, and how the rows
 * the write affects are counted.
 *
 * ZTD has the database evaluate every value a write proposes and then writes the rows into the shadow itself, so
 * what the database would do with each proposed row is decided here. The rules differ from one database to the
 * next, and so does each rule that looks the same: MySQL writes an implicit default in place of some NULLs that
 * PostgreSQL refuses, and counts a REPLACE that deletes a row as two where SQLite counts it as one. Each database
 * states its own policy, as a composition of its {@see RowRequirement}s and its {@see RowCounting}; a mutation
 * applies whichever policy it is given, row by row, and knows none of the rules.
 *
 * A rule that decides a value the database stores, rather than whether a row is written, belongs to the result
 * select of the database, because the statement reads that value again: to find the rows it collides with and to
 * evaluate an upsert.
 */
interface WritePolicy
{
    /**
     * Returns the refusal the database gives a row a write proposes, or null when it writes the row.
     */
    public function refusal(ProposedRow $row): ?SimulationException;

    /**
     * Returns how the database counts the rows a write affects.
     */
    public function counting(): RowCounting;
}
