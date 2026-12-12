<?php

declare(strict_types=1);

namespace ZtdQuery\Shadow\Mutation\Row;

/**
 * What an UPDATE does with a row the table would not accept.
 *
 * A plain UPDATE refuses the whole statement on the first such row. The
 * statement can ask for something else instead: MySQL's `UPDATE IGNORE` leaves
 * a row that would repeat a key as it was, and SQLite's `UPDATE OR IGNORE` and
 * `UPDATE OR REPLACE` skip the row, or delete the rows it would collide with.
 */
enum UpdateConflictAction
{
    /** Refuse the statement, leaving every row as it was. */
    case Abort;

    /** Leave a row that breaks any constraint as it was (SQLite `OR IGNORE`). */
    case Ignore;

    /**
     * Leave a row that would repeat a key as it was (MySQL `IGNORE`).
     *
     * MySQL writes a column's implicit default in place of a null it will not
     * take, which ZTD does not model, so nullability is not checked.
     */
    case IgnoreDuplicates;

    /** Delete the rows a row would collide with on a key (SQLite `OR REPLACE`). */
    case Replace;
}
