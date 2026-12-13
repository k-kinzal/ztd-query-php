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
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Large]
final class YearColumnTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerWrites(): iterable
    {
        yield '#339 UPDATE to a two-digit year from 00 to 69' => ['UPDATE years SET y = 34 WHERE id = 2', 'SELECT * FROM years ORDER BY id'];
        yield '#364 UPDATE to a two-digit year' => ['UPDATE years SET y = 30 WHERE id = 1', 'SELECT * FROM years ORDER BY id'];
        yield '#375 UPDATE to 53' => ['UPDATE years SET y = 53 WHERE id = 2', 'SELECT * FROM years ORDER BY id'];
        yield '#403 UPDATE to 1' => ['UPDATE years SET y = 1 WHERE id = 2', 'SELECT * FROM years ORDER BY id'];
        yield '#434 UPDATE to 9' => ['UPDATE years SET y = 9 WHERE id = 3', 'SELECT * FROM years ORDER BY id'];
        yield '#416 UPDATE to 21' => ['UPDATE years SET y = 21 WHERE id = 2', 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE to a two-digit year from 70 to 99' => ['UPDATE years SET y = 75 WHERE id = 3', 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE to a two-digit year written as a string' => ["UPDATE years SET y = '26' WHERE id = 1", 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE to the integer 0 is the year 0000' => ['UPDATE years SET y = 0 WHERE id = 3', 'SELECT * FROM years ORDER BY id'];
        yield "UPDATE to the string '0' is the year 2000" => ["UPDATE years SET y = '0' WHERE id = 3", 'SELECT * FROM years ORDER BY id'];
        yield '#350 UPDATE to the year a row holds changes no row' => ['UPDATE years SET y = 26 WHERE id = 3', 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE to 0000 of a row holding 0000 changes no row' => ['UPDATE years SET y = 0 WHERE id = 4', 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE that reads a year assigned before it' => ['UPDATE years SET y = 26, n = y + 1 WHERE id = 1', 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE of every row' => ['UPDATE years SET y = 26', 'SELECT * FROM years ORDER BY id'];
        yield 'UPDATE matching a two-digit year' => ['UPDATE years SET n = 7 WHERE y = 26', 'SELECT * FROM years ORDER BY id'];
        yield 'INSERT of a two-digit year' => ['INSERT INTO years (id, y) VALUES (6, 26)', 'SELECT * FROM years ORDER BY id'];
        yield 'INSERT of several years' => ["INSERT INTO years (id, y) VALUES (6, 0), (7, '0'), (8, 99)", 'SELECT * FROM years ORDER BY id'];
        yield 'INSERT ... SELECT of a YEAR column' => ['INSERT INTO years (id, y, n) SELECT id + 10, y, y FROM years', 'SELECT * FROM years ORDER BY id'];
        yield 'DELETE matching a two-digit year' => ['DELETE FROM years WHERE y = 26', 'SELECT * FROM years ORDER BY id'];
        yield 'DELETE matching the year 0000' => ['DELETE FROM years WHERE y = 0', 'SELECT * FROM years ORDER BY id'];
        yield '#343 SELECT matching a two-digit year' => ['UPDATE years SET y = 30 WHERE id = 1', 'SELECT id, y FROM years WHERE y = 26'];
        yield 'SELECT matching a two-digit year in a list' => ['UPDATE years SET n = 1 WHERE id = 1', 'SELECT id FROM years WHERE y IN (26, 90) ORDER BY id'];
        yield 'SELECT of a YEAR column as a string' => ['UPDATE years SET n = 1 WHERE id = 1', 'SELECT id, CONCAT(y) AS s, y + 0 AS i FROM years ORDER BY id'];
    }

    #[DataProvider('providerWrites')]
    public function testYearColumnAnswersAsMySqlDoes(string $write, string $query): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        $rows = 'INSERT INTO years (id, y) VALUES (1, 1990), (2, 1907), (3, 2026), (4, 0), (5, NULL)';
        try {
            $raw->exec('CREATE TABLE years (id INT PRIMARY KEY, y YEAR, n INT)');
            $raw->exec($rows);
            $expectedCount = $raw->exec($write);
            $native = $raw->query($query);
            self::assertNotFalse($native);
            $expected = $native->fetchAll(PDO::FETCH_ASSOC);
            $raw->exec('DELETE FROM years');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actualCount = $ztd->exec($write);
            $actual = $ztd->query($query);
            self::assertNotFalse($actual);

            self::assertSame([$expectedCount, $expected], [$actualCount, $actual->fetchAll(PDO::FETCH_ASSOC)]);
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerUpserts(): iterable
    {
        yield 'ON DUPLICATE KEY UPDATE to a two-digit year' => ['INSERT INTO years (id, y) VALUES (1, 30) ON DUPLICATE KEY UPDATE y = 26'];
        yield 'ON DUPLICATE KEY UPDATE to the year 0000 inserted' => ['INSERT INTO years (id, y) VALUES (1, 0) ON DUPLICATE KEY UPDATE y = VALUES(y)'];
        yield 'ON DUPLICATE KEY UPDATE to the year of the row alias' => ['INSERT INTO years (id, y) VALUES (1, 0) AS new ON DUPLICATE KEY UPDATE y = new.y'];
        yield 'ON DUPLICATE KEY UPDATE reading a year assigned before it' => ['INSERT INTO years (id, y) VALUES (1, 30) ON DUPLICATE KEY UPDATE y = 26, n = y + 1'];
    }

    #[DataProvider('providerUpserts')]
    public function testUpsertLeavesTheYearMySqlLeaves(string $upsert): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        $rows = 'INSERT INTO years (id, y) VALUES (1, 1990), (2, 1907)';
        try {
            $raw->exec('CREATE TABLE years (id INT PRIMARY KEY, y YEAR, n INT)');
            $raw->exec($rows);
            $raw->exec($upsert);
            $native = $raw->query('SELECT * FROM years ORDER BY id');
            self::assertNotFalse($native);
            $expected = $native->fetchAll(PDO::FETCH_ASSOC);
            $raw->exec('DELETE FROM years');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $ztd->exec($upsert);
            $actual = $ztd->query('SELECT * FROM years ORDER BY id');
            self::assertNotFalse($actual);

            self::assertSame($expected, $actual->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerTables(): iterable
    {
        yield 'a table of no row' => ['SELECT 1 FROM DUAL WHERE FALSE'];
        yield 'a table of one row' => ['INSERT INTO years (id, y) VALUES (1, 0)'];
        yield 'a table of two rows' => ['INSERT INTO years (id, y) VALUES (1, 0), (2, 2026)'];
    }

    #[DataProvider('providerTables')]
    public function testYearColumnReadsAsAYearColumn(string $rows): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        try {
            $raw->exec('CREATE TABLE years (id INT PRIMARY KEY, y YEAR)');
            $raw->query($rows);
            $native = $raw->query('SELECT y FROM years ORDER BY id');
            self::assertNotFalse($native);
            $expected = [$native->getColumnMeta(0)['native_type'] ?? null, $native->fetchAll(PDO::FETCH_COLUMN)];
            $raw->exec('DELETE FROM years');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->query($rows);
            $actual = $ztd->query('SELECT y FROM years ORDER BY id');
            self::assertNotFalse($actual);

            self::assertSame($expected, [$actual->getColumnMeta(0)['native_type'] ?? null, $actual->fetchAll(PDO::FETCH_COLUMN)]);
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
