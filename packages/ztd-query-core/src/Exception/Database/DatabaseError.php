<?php

declare(strict_types=1);

namespace ZtdQuery\Exception\Database;

/**
 * What a database reports when it refuses a statement: its SQLSTATE, its error code and its message.
 *
 * ZTD refuses some statements itself, in the database's place, because the statement never reaches the
 * database: a simulated write that repeats a key, or SQL the database could not parse. An application tells
 * such failures apart by what the database reports, so the refusal carries what the database would have
 * reported for the same statement, in the database's own words. An adapter presents it the way its driver
 * presents an error of the database.
 *
 * The message is the database's message alone, without anything a driver or client library adds around
 * it, such as PDO's `SQLSTATE[...]` prefix or the severity libpq puts before a PostgreSQL message.
 * PostgreSQL reports a detail, a hint and the position in the statement apart from its message, and a client
 * library lays them out itself, so they are kept apart here too.
 * @visibility public
 * @example Describe a repeated primary key as MySQL reports it
 *     $error = new \ZtdQuery\Exception\Database\DatabaseError('23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'");
 *     $error->sqlState // => '23000'
 *     $error->driverErrorCode // => 1062
 *     $error->message // => "Duplicate entry '1' for key 't.PRIMARY'"
 * @example Describe a PostgreSQL syntax error with the position it points at
 *     $error = new \ZtdQuery\Exception\Database\DatabaseError('42601', null, 'syntax error at or near "SELEC"', null, 1);
 *     $error->position // => 1
 *     $error->detail // => null
 */
final class DatabaseError
{
    /**
     * @param string $sqlState The SQLSTATE the database reports, five characters such as `23000`
     * @param int|null $driverErrorCode The error code the database reports, such as MySQL's 1062 or SQLite's 19,
     *     or null when the database reports none, as PostgreSQL does
     * @param string $message The database's message, as it words it
     * @param string|null $detail The detail the database reports apart from the message, or null when it reports none
     * @param int|null $position The 1-based character in the statement as written that the database points at,
     *     or null when it points at none
     * @param string|null $hint The hint the database reports apart from the message, or null when it reports none
     */
    public function __construct(
        public readonly string $sqlState,
        public readonly ?int $driverErrorCode,
        public readonly string $message,
        public readonly ?string $detail = null,
        public readonly ?int $position = null,
        public readonly ?string $hint = null,
    ) {
    }
}
