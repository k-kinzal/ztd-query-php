<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Failure;
use ZtdQuery\Adapter\Pdo\ZtdPdo;
use ZtdQuery\Config\UnknownSchemaBehavior;
use ZtdQuery\Config\UnsupportedSqlBehavior;
use ZtdQuery\Config\ZtdConfig;

/**
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Medium]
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
    }

    #[DataProvider('providerStatementsNamingTheDroppedTable')]
    public function testADroppedTableIsRefusedAsSqliteRefusesIt(string $sql): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $native->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $native->exec('CREATE TABLE kept (id INTEGER PRIMARY KEY)');
        $native->exec('DROP TABLE users');
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $raw->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $raw->exec("INSERT INTO users (id, name) VALUES (99, 'physical row')");
        $raw->exec('CREATE TABLE kept (id INTEGER PRIMARY KEY)');
        $ztd = ZtdPdo::fromPdo($raw, new ZtdConfig(UnsupportedSqlBehavior::Ignore, UnknownSchemaBehavior::Passthrough));
        $ztd->exec('DROP TABLE users');

        $refusal = Failure::of($ztd, $sql);

        self::assertSame('SQLSTATE[HY000]: General error: 1 no such table: users', $refusal);
        self::assertSame(Failure::of($native, $sql), $refusal);
    }

    public function testATableCreatedAgainAfterItWasDroppedStartsEmpty(): void
    {
        $ztd = ZtdPdo::fromPdo(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
        $ztd->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
        $ztd->exec("INSERT INTO users (id, name) VALUES (1, 'a')");
        $ztd->exec('DROP TABLE users');
        Failure::of($ztd, "INSERT INTO users (id, name) VALUES (3, 'stray')");
        $ztd->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');

        $statement = $ztd->query('SELECT * FROM users');

        self::assertNotFalse($statement);
        self::assertSame([], $statement->fetchAll(PDO::FETCH_ASSOC));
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
    public function testAnInsertIntoAMissingTableIsPassedToSqlite(string $sql): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ztd = ZtdPdo::fromPdo(new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));

        self::assertSame(Failure::of($native, $sql), Failure::of($ztd, $sql));
        self::assertSame(Failure::of($native, 'SELECT * FROM nosuch'), Failure::of($ztd, 'SELECT * FROM nosuch'));
    }

    #[DataProvider('providerInsertsIntoAMissingTable')]
    public function testAnInsertIntoAMissingTableFollowsTheUnknownSchemaPolicy(string $sql): void
    {
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $raw->exec('CREATE TABLE known (id INTEGER PRIMARY KEY)');
        $ztd = ZtdPdo::fromPdo($raw, new ZtdConfig(UnsupportedSqlBehavior::Exception, UnknownSchemaBehavior::Exception));

        self::assertSame('Unknown table: nosuch', Failure::of($ztd, $sql));
    }
}
