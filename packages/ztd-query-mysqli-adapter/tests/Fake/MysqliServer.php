<?php

declare(strict_types=1);

namespace Tests\Fake;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use Testcontainers\Testcontainers;

/**
 * Connects to the MySQL server the integration tests run against.
 */
final class MysqliServer
{
    /**
     * A new native connection to the server.
     */
    public static function connect(): mysqli
    {
        return new mysqli(...self::credentials());
    }

    /**
     * A new native connection to the server, whose sql_mode has the modes added.
     */
    public static function connectWithModes(string $sqlMode): mysqli
    {
        $connection = self::connect();
        $connection->query("SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), NULLIF('" . $connection->real_escape_string($sqlMode) . "', ''))");

        return $connection;
    }

    /**
     * The host, user, password, database and port of the server, in the order mysqli takes them.
     *
     * @return array{string, string, string, string, int}
     */
    public static function credentials(): array
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);

        return [$endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port];
    }
}
