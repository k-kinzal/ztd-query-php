<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql;

use Container\Endpoint;
use Container\PostgreSqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Failure;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Config\UnknownSchemaBehavior;
use ZtdQuery\Config\UnsupportedSqlBehavior;
use ZtdQuery\Config\ZtdConfig;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
final class DroppedTableReadTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerStatementsNamingTheDroppedTable(): iterable
    {
        yield 'SELECT' => ['SELECT id, name FROM users'];
        yield 'SELECT through a join' => ['SELECT k.id FROM kept k JOIN users u ON u.id = k.id'];
        yield 'SELECT through a subquery' => ['SELECT id FROM kept WHERE id IN (SELECT id FROM users)'];
        yield 'INSERT VALUES' => ["INSERT INTO users (id, name) VALUES (3, 'stray')"];
        yield 'INSERT SELECT' => ["INSERT INTO users (id, name) SELECT 3, 'x'"];
        yield 'INSERT reading the dropped table' => ['INSERT INTO kept (id) SELECT id FROM users'];
        yield 'UPDATE' => ["UPDATE users SET name = 'b'"];
        yield 'DELETE' => ['DELETE FROM users'];
    }

    #[DataProvider('providerStatementsNamingTheDroppedTable')]
    public function testADroppedTableIsRefusedAsPostgreSqlRefusesIt(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = PostgreSqlParity::schema($raw);

        try {
            $raw->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(20))');
            $raw->exec("INSERT INTO users (id, name) VALUES (99, 'physical row')");
            $raw->exec('CREATE TABLE kept (id INTEGER PRIMARY KEY)');
            $ztd = ZtdPdo::fromPdo($raw, new ZtdConfig(UnsupportedSqlBehavior::Ignore, UnknownSchemaBehavior::Passthrough));
            $ztd->exec('DROP TABLE users');
            $refusal = Failure::of($ztd, $sql);
            $raw->exec('DROP TABLE users');
            $native = Failure::of($raw, $sql);
        } finally {
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        }

        self::assertSame('SQLSTATE[42P01]: Undefined table: 7 ERROR:  relation "users" does not exist', $refusal);
        self::assertStringContainsString($refusal, $native);
    }

    public function testATableCreatedAgainAfterItWasDroppedStartsEmpty(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = PostgreSqlParity::schema($raw);

        try {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(20))');
            $ztd->exec("INSERT INTO users (id, name) VALUES (1, 'a')");
            $ztd->exec('DROP TABLE users');
            Failure::of($ztd, "INSERT INTO users (id, name) VALUES (3, 'stray')");
            $ztd->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name VARCHAR(20))');
            $statement = $ztd->query('SELECT * FROM users');
            $rows = $statement === false ? null : $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        }

        self::assertSame([], $rows);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerInsertsIntoAMissingTable(): iterable
    {
        yield 'INSERT VALUES' => ["INSERT INTO nosuch (id, name) VALUES (1, 'Alice')"];
        yield 'INSERT SELECT' => ["INSERT INTO nosuch (id, name) SELECT 1, 'x'"];
    }

    #[DataProvider('providerInsertsIntoAMissingTable')]
    public function testAnInsertIntoAMissingTableInAnEmptySessionIsPassedToPostgreSql(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = PostgreSqlParity::schema($raw);

        try {
            $ztd = ZtdPdo::fromPdo($raw);
            $refusal = Failure::of($ztd, $sql);
            $read = Failure::of($ztd, 'SELECT * FROM nosuch');
            $native = Failure::of($raw, $sql);
        } finally {
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        }

        self::assertSame($native, $refusal);
        self::assertStringContainsString('relation "nosuch" does not exist', $read);
    }

    #[DataProvider('providerInsertsIntoAMissingTable')]
    public function testAnInsertIntoAMissingTableInAnEmptySessionFollowsTheUnknownSchemaPolicy(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $schema = PostgreSqlParity::schema($raw);

        try {
            $ztd = ZtdPdo::fromPdo($raw, new ZtdConfig(UnsupportedSqlBehavior::Exception, UnknownSchemaBehavior::Exception));
            $refusal = Failure::of($ztd, $sql);
        } finally {
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $schema));
        }

        self::assertSame('Unknown table: nosuch', $refusal);
    }
}
