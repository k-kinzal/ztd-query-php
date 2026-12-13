<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Driver;

use mysqli;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\StatementInterface;

/**
 * mysqli adapter implementing ConnectionInterface for ZTD layer.
 *
 * This class wraps a mysqli instance and provides the minimal interface
 * required by the ZTD session for executing queries.
 */
final class MysqliConnection implements ConnectionInterface
{
    private MysqliLink $link;

    /**
     * Adapt an existing native connection for the ZTD session.
     *
     * The connection may be a ZtdMysqli, whose query() applies ZTD, so the
     * session's own statements are sent with mysqli_query().
     */
    public function __construct(mysqli|MysqliLink $mysqli)
    {
        $this->link = $mysqli instanceof MysqliLink ? $mysqli : new MysqliLink($mysqli);
    }

    /**
     * {@inheritDoc}
     *
     * @throws DatabaseException On database error.
     */
    public function query(string $sql): StatementInterface|false
    {
        $mysqli = $this->link->connection();
        $result = mysqli_query($mysqli, $sql);

        if ($result === false) {
            if ($mysqli->errno !== 0) {
                throw new DatabaseException(
                    $mysqli->error,
                    $mysqli->errno,
                    $mysqli->errno
                );
            }
            return false;
        }

        if ($result === true) {
            return new MysqliResultStatement(null, (int) $mysqli->affected_rows);
        }

        return new MysqliResultStatement($result, (int) $mysqli->affected_rows);
    }

}
