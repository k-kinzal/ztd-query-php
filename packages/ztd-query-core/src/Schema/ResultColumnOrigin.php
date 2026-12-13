<?php

declare(strict_types=1);

namespace ZtdQuery\Schema;

/**
 * The column of a session table that a result column reads as it is, with nothing computed from it.
 *
 * The server reports such a column with the metadata of the table column: its type, length,
 * flags, table and database. A rewritten read takes the column from a CTE instead, whose
 * metadata the server derives from the values it holds, so a driver that reports result
 * metadata takes it from the origin instead.
 *
 * @example Name the column a result column reads
 *     $origin = new \ZtdQuery\Schema\ResultColumnOrigin('shop', 'users', 'id');
 *     $origin->table // => 'users'
 *     $origin->column // => 'id'
 */
final class ResultColumnOrigin
{
    /**
     * @param string|null $database The database the table belongs to, or null when there is no current database.
     * @param string $table The session table, as the session names it.
     * @param string $column The column, as the table declares it.
     */
    public function __construct(
        public readonly ?string $database,
        public readonly string $table,
        public readonly string $column,
    ) {
    }
}
