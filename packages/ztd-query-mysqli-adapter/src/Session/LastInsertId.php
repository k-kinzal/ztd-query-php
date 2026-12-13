<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli;
use WeakMap;
use ZtdQuery\QueryExecutor;

/**
 * What LAST_INSERT_ID() answers on a connection whose inserts ZTD simulates.
 *
 * A simulated insert writes no row, so the server's LAST_INSERT_ID() does not move. Before ZTD sends the next
 * statement on the connection, it runs DO LAST_INSERT_ID() with the key the session's last insert generated, which
 * sets it as the insert would have. The result properties of the insert itself (insert_id, affected_rows, info)
 * stay those of the SELECT that read its rows back.
 *
 * @example Answer the key of the last simulated insert
 *     $container = \Testcontainers\Testcontainers::run(\Container\MySqlRelease::fromEnvironment());
 *     $endpoint = $container->getData(\Container\Endpoint::class);
 *     $native = new \mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
 *     $execution = new \ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution($native);
 *     $execution->query('CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, body VARCHAR(10))', MYSQLI_STORE_RESULT);
 *     $execution->query("INSERT INTO notes (body) VALUES ('a')", MYSQLI_STORE_RESULT);
 *     \ZtdQuery\Adapter\Mysqli\Session\LastInsertId::of($execution->executor()) // => 1
 *     $execution->query('SELECT LAST_INSERT_ID() AS id', MYSQLI_STORE_RESULT)->fetch_all(MYSQLI_ASSOC) // => [['id' => '1']]
 *     $native->close();
 */
final class LastInsertId
{
    /**
     * The key each connection's LAST_INSERT_ID() was last set to.
     *
     * @var WeakMap<mysqli, string>|null
     */
    private static ?WeakMap $set = null;

    /**
     * The key the session's last simulated insert generated, as LAST_INSERT_ID() answers it, or 0 when none has.
     */
    public static function of(QueryExecutor $executor): int|string
    {
        $key = $executor->session()->lastInsertId();
        if ($key === false) {
            return 0;
        }
        $number = filter_var($key, FILTER_VALIDATE_INT);

        return $number === false ? $key : $number;
    }

    /**
     * Set the connection's LAST_INSERT_ID() to the key the session's last simulated insert generated, unless it is
     * already set to it.
     */
    public static function apply(mysqli $connection, QueryExecutor $executor): void
    {
        $key = $executor->session()->lastInsertId();
        self::$set ??= new WeakMap();
        if ($key === false || !ctype_digit($key) || (self::$set[$connection] ?? null) === $key) {
            return;
        }
        self::$set[$connection] = $key;
        mysqli_real_query($connection, sprintf('DO LAST_INSERT_ID(%s)', $key));
    }
}
