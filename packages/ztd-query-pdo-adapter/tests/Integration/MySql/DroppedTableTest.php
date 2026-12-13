<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Failure;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Config\UnknownSchemaBehavior;
use ZtdQuery\Config\UnsupportedSqlBehavior;
use ZtdQuery\Config\ZtdConfig;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class DroppedTableTest extends TestCase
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
        yield 'TRUNCATE' => ['TRUNCATE TABLE users'];
    }

    #[DataProvider('providerStatementsNamingTheDroppedTable')]
    public function testADroppedTableIsRefusedAsMySqlRefusesIt(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $raw->exec('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
            $raw->exec("INSERT INTO users (id, name) VALUES (99, 'physical row')");
            $raw->exec('CREATE TABLE kept (id INT PRIMARY KEY)');
            $ztd = ZtdPdo::fromPdo($raw, new ZtdConfig(UnsupportedSqlBehavior::Ignore, UnknownSchemaBehavior::Passthrough));
            $ztd->exec('DROP TABLE users');
            $refusal = Failure::of($ztd, $sql);
            $raw->exec('DROP TABLE users');
            $native = Failure::of($raw, $sql);
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }

        self::assertSame(sprintf("SQLSTATE[42S02]: Base table or view not found: 1146 Table '%s.users' doesn't exist", $database), $refusal);
        self::assertSame($native, $refusal);
    }

    public function testATableCreatedAgainAfterItWasDroppedStartsEmpty(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
            $ztd->exec("INSERT INTO users (id, name) VALUES (1, 'a')");
            $ztd->exec('DROP TABLE users');
            Failure::of($ztd, "INSERT INTO users (id, name) VALUES (3, 'stray')");
            $ztd->exec('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(20))');
            $statement = $ztd->query('SELECT * FROM users');
            $rows = $statement === false ? null : $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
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
        yield 'INSERT SET' => ["INSERT INTO nosuch SET id = 1, name = 'x'"];
        yield 'REPLACE' => ["REPLACE INTO nosuch (id, name) VALUES (1, 'x')"];
    }

    #[DataProvider('providerInsertsIntoAMissingTable')]
    public function testAnInsertIntoAMissingTableIsPassedToMySql(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $raw->exec('CREATE TABLE known (id INT PRIMARY KEY)');
            $ztd = ZtdPdo::fromPdo($raw);
            $refusal = Failure::of($ztd, $sql);
            $read = Failure::of($ztd, 'SELECT * FROM nosuch');
            $native = Failure::of($raw, $sql);
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }

        self::assertSame($native, $refusal);
        self::assertStringContainsString(sprintf("Table '%s.nosuch' doesn't exist", $database), $read);
    }

    #[DataProvider('providerInsertsIntoAMissingTable')]
    public function testAnInsertIntoAMissingTableFollowsTheUnknownSchemaPolicy(string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));

        try {
            $raw->exec('CREATE TABLE known (id INT PRIMARY KEY)');
            $ztd = ZtdPdo::fromPdo($raw, new ZtdConfig(UnsupportedSqlBehavior::Exception, UnknownSchemaBehavior::Exception));
            $refusal = Failure::of($ztd, $sql);
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }

        self::assertSame('Unknown table: nosuch', $refusal);
    }
}
