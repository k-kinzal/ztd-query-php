<?php

declare(strict_types=1);

namespace ZtdQuery\Adapter\Mysqli\Session;

use mysqli;
use WeakMap;

/**
 * What LAST_INSERT_ID() answers on a connection whose inserts ZTD simulates.
 *
 * A simulated insert writes no row, so the server's LAST_INSERT_ID() does not move. The key it answers is the first
 * AUTO_INCREMENT value the last insert that generated one was given; a key the statement gives itself does not count.
 * Before ZTD sends the next statement on the connection, it runs DO LAST_INSERT_ID() with that key, which sets it as
 * the insert would have. The result properties of the insert itself (insert_id, affected_rows, info)
 * stay those of the SELECT that read its rows back.
 *
 * @example Answer the key of the last simulated insert
 *     $container = \Testcontainers\Testcontainers::run(\Container\MySqlRelease::fromEnvironment());
 *     $endpoint = $container->getData(\Container\Endpoint::class);
 *     $native = new \mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
 *     $execution = new \ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution($native);
 *     $execution->query('CREATE TABLE notes (id INT AUTO_INCREMENT PRIMARY KEY, body VARCHAR(10))', MYSQLI_STORE_RESULT);
 *     $execution->query("INSERT INTO notes (body) VALUES ('a')", MYSQLI_STORE_RESULT);
 *     \ZtdQuery\Adapter\Mysqli\Session\LastInsertId::of($native) // => 1
 *     $execution->query('SELECT LAST_INSERT_ID() AS id', MYSQLI_STORE_RESULT)->fetch_all(MYSQLI_ASSOC) // => [['id' => '1']]
 *     $native->close();
 */
final class LastInsertId
{
    /**
     * The first key the last simulated insert that generated keys on each connection generated.
     *
     * @var WeakMap<mysqli, int>|null
     */
    private static ?WeakMap $generated = null;

    /**
     * The key each connection's LAST_INSERT_ID() is still to be set to.
     *
     * @var WeakMap<mysqli, int>|null
     */
    private static ?WeakMap $pending = null;

    /**
     * Remember the key a simulated statement on the connection generated, when it inserted a row with one.
     *
     * MySQL reports the first generated key as the statement's insert id only when it inserted a row with it; an
     * INSERT IGNORE that skipped every row, or an upsert that only updated, reports another and leaves
     * LAST_INSERT_ID() as it was.
     *
     * @param int|null $key The first key the statement generated, read off the rows it produced, or null when it generated none
     * @param string|false $reported The insert id the session reports after the statement
     */
    public static function remember(mysqli $connection, ?int $key, string|false $reported): void
    {
        if ($key === null || $reported !== (string) $key) {
            return;
        }
        self::$generated ??= new WeakMap();
        self::$pending ??= new WeakMap();
        self::$generated[$connection] = $key;
        self::$pending[$connection] = $key;
    }

    /**
     * The key LAST_INSERT_ID() answers after the simulated inserts on the connection, or 0 when none generated one.
     */
    public static function of(mysqli $connection): int
    {
        return self::$generated[$connection] ?? 0;
    }

    /**
     * Set the connection's LAST_INSERT_ID() to the key the last simulated insert generated, once per insert.
     */
    public static function apply(mysqli $connection): void
    {
        $key = self::$pending[$connection] ?? null;
        if ($key === null || self::$pending === null) {
            return;
        }
        unset(self::$pending[$connection]);
        mysqli_real_query($connection, sprintf('DO LAST_INSERT_ID(%d)', $key));
    }
}
