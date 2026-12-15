<?php

declare(strict_types=1);

namespace Tests\Fake\Conformance\PostgreSql;

use Container\Endpoint;
use Container\PostgreSqlRelease;
use PDO;
use Testcontainers\Testcontainers;

/**
 * One connection to PostgreSQL per test process, set to a schema of its own that is dropped when the process ends,
 * so that the cases of a conformance test share a connection instead of opening one each.
 */
final class PostgreSqlScratch
{
    private static ?PDO $pdo = null;

    /**
     * Returns the connection, opening it and creating its schema on first use.
     */
    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }
        $endpoint = Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $pdo = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = 'ztd_' . bin2hex(random_bytes(8));
        $pdo->exec(sprintf('CREATE SCHEMA "%s"', $schema));
        $pdo->exec(sprintf('SET search_path TO "%s"', $schema));
        register_shutdown_function(static fn () => $pdo->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema)));

        return self::$pdo = $pdo;
    }
}
