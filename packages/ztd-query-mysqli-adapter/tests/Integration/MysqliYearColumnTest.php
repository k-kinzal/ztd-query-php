<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliYearColumnTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerWrites(): iterable
    {
        yield '#343 a two-digit year matches the year a row holds' => ['UPDATE years SET y = 30 WHERE id = 1', 'SELECT y FROM years WHERE y = 26'];
        yield '#364 UPDATE to a two-digit year' => ['UPDATE years SET y = 30 WHERE id = 1', 'SELECT y FROM years ORDER BY id'];
        yield '#389 UPDATE to a two-digit year from 00 to 69' => ['UPDATE years SET y = 5 WHERE id = 2', 'SELECT y FROM years ORDER BY id'];
        yield 'UPDATE to the integer 0 is the year 0000' => ['UPDATE years SET y = 0 WHERE id = 3', 'SELECT y FROM years ORDER BY id'];
        yield 'INSERT of a two-digit year' => ['INSERT INTO years (id, y) VALUES (4, 26)', 'SELECT y FROM years ORDER BY id'];
    }

    #[DataProvider('providerWrites')]
    public function testYearColumnAnswersAsMySqlDoes(string $write, string $query): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw->query(sprintf('CREATE DATABASE `%s`', $database));
        $raw->select_db($database);
        $rows = 'INSERT INTO years (id, y) VALUES (1, 1990), (2, 1907), (3, 2026)';
        try {
            $raw->query('CREATE TABLE years (id INT PRIMARY KEY, y YEAR)');
            $raw->query($rows);
            $raw->query($write);
            $native = $raw->query($query);
            self::assertInstanceOf(mysqli_result::class, $native);
            $expected = $native->fetch_all(MYSQLI_NUM);
            $raw->query('DELETE FROM years');

            $ztd = ZtdMysqli::fromMysqli($raw);
            $ztd->query($rows);
            $ztd->query($write);
            $actual = $ztd->query($query);
            self::assertInstanceOf(mysqli_result::class, $actual);

            self::assertSame($expected, $actual->fetch_all(MYSQLI_NUM));
        } finally {
            $raw->query(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }
    }
}
