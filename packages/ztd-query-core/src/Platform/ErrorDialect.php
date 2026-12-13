<?php

declare(strict_types=1);

namespace ZtdQuery\Platform;

use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\SimulationException;

/**
 * Words ZTD's refusals the way the database words its own.
 *
 * ZTD refuses some statements in the database's place: a simulated write never reaches the database, so
 * ZTD itself refuses a row that repeats a key, and SQL it cannot parse is SQL the database could not parse
 * either. An application handles those failures by what the database reports, such as MySQL's error 1062
 * or PostgreSQL's SQLSTATE 23505, so each is given what the database reports for the same statement.
 *
 * A rewriter implements this when it knows its database's errors. A refusal that carries the database's
 * words itself, through SimulationException::databaseError(), needs nothing from here.
 */
interface ErrorDialect
{
    /**
     * Answers what the database reports for a statement ZTD refuses in its place.
     *
     * @param SimulationException $refusal The refusal ZTD raised
     *
     * @return DatabaseError|null What the database reports, or null when the database would not refuse the
     *     statement, as for SQL ZTD cannot simulate
     */
    public function refusal(SimulationException $refusal): ?DatabaseError;

    /**
     * Answers the refusal a failure the database reported for a rewritten statement stands for.
     *
     * Some refusals can only be decided while the database runs the rewritten statement, and the only way
     * a statement can fail there is with an error of the database's choosing; ZTD makes the database fail
     * it with a message it chose instead. This tells such a message apart from the database's own.
     *
     * @param string $message The message the database reported, as the driver gives it
     *
     * @return DatabaseError|null What the database reports for the statement as written, or null when the
     *     message is the database's own
     */
    public function raisedRefusal(string $message): ?DatabaseError;
}
