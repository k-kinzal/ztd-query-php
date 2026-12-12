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
final class UpdateAssignmentConversionTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerUpdates(): iterable
    {
        yield 'a decimal assigned to an INT column is rounded' => ['UPDATE vals SET i = 1.6 WHERE id = 1'];
        yield 'a decimal assigned to a TINYINT UNSIGNED column is rounded' => ['UPDATE vals SET ti = 2.5 WHERE id = 1'];
        yield 'a bit literal assigned to a BIT column is its number' => ["UPDATE vals SET b = b'101' WHERE id = 1"];
        yield 'a value that converts to the value a row holds changes no row' => ['UPDATE vals SET i = -2.4 WHERE id = 1'];
        yield 'a FLOAT value a row holds changes no row' => ['UPDATE vals SET f = 1.1 WHERE id = 1'];
        yield 'a DECIMAL value is rounded to the scale' => ['UPDATE vals SET d = 1.005 WHERE id = 1'];
        yield 'an assignment reads a value converted before it' => ['UPDATE vals SET i = 1.6, d = i / 4 WHERE id = 1'];
    }

    #[DataProvider('providerUpdates')]
    public function testUpdateStoresTheValueMySqlStores(string $update): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        $vals = 'INSERT INTO vals VALUES (1, -2, 1, 0, 1.1, 1.00), (2, 3, 2, 1, 2.5, 2.00)';
        $refs = 'INSERT INTO refs VALUES (1, 1)';
        $query = 'SELECT vals.*, HEX(b) AS bits, refs.r FROM vals LEFT JOIN refs ON refs.id = vals.id ORDER BY vals.id';
        try {
            $raw->exec('CREATE TABLE vals (id INT PRIMARY KEY, i INT, ti TINYINT UNSIGNED, b BIT(3), f FLOAT, d DECIMAL(5,2))');
            $raw->exec('CREATE TABLE refs (id INT PRIMARY KEY, r INT)');
            $raw->exec($vals);
            $raw->exec($refs);
            $expectedCount = $raw->exec($update);
            $native = $raw->query($query);
            self::assertNotFalse($native);
            $expected = $native->fetchAll(PDO::FETCH_ASSOC);
            $raw->exec('DELETE FROM vals');
            $raw->exec('DELETE FROM refs');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($vals);
            $ztd->exec($refs);
            $actualCount = $ztd->exec($update);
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
    public static function providerWrites(): iterable
    {
        yield 'a multi-table UPDATE converts the values of every table' => ['UPDATE vals JOIN refs ON refs.id = vals.id SET vals.i = 1.6, refs.r = 2.5'];
        yield 'ON DUPLICATE KEY UPDATE rounds a decimal assigned to an INT column' => ['INSERT INTO vals (id) VALUES (1) ON DUPLICATE KEY UPDATE i = 1.6'];
        yield 'ON DUPLICATE KEY UPDATE assigns a bit literal to a BIT column as its number' => ["INSERT INTO vals (id) VALUES (1) ON DUPLICATE KEY UPDATE b = b'101'"];
        yield 'ON DUPLICATE KEY UPDATE reads a value converted before it' => ['INSERT INTO vals (id) VALUES (1) ON DUPLICATE KEY UPDATE i = 1.6, d = i / 4'];
    }

    #[DataProvider('providerWrites')]
    public function testWriteStoresTheValueMySqlStores(string $write): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        $vals = 'INSERT INTO vals VALUES (1, -2, 1, 0, 1.1, 1.00)';
        $refs = 'INSERT INTO refs VALUES (1, 1)';
        $query = 'SELECT vals.*, HEX(b) AS bits, refs.r FROM vals LEFT JOIN refs ON refs.id = vals.id ORDER BY vals.id';
        try {
            $raw->exec('CREATE TABLE vals (id INT PRIMARY KEY, i INT, ti TINYINT UNSIGNED, b BIT(3), f FLOAT, d DECIMAL(5,2))');
            $raw->exec('CREATE TABLE refs (id INT PRIMARY KEY, r INT)');
            $raw->exec($vals);
            $raw->exec($refs);
            $raw->exec($write);
            $native = $raw->query($query);
            self::assertNotFalse($native);
            $expected = $native->fetchAll(PDO::FETCH_ASSOC);
            $raw->exec('DELETE FROM vals');
            $raw->exec('DELETE FROM refs');

            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($vals);
            $ztd->exec($refs);
            $ztd->exec($write);
            $actual = $ztd->query($query);
            self::assertNotFalse($actual);

            self::assertSame($expected, $actual->fetchAll(PDO::FETCH_ASSOC));
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
