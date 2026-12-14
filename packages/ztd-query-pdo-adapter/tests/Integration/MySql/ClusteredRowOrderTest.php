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
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * MySQL meets the rows of a table it scans in the order of its clustered index, not in the order they were
 * inserted: an UPDATE or DELETE without ORDER BY, and the copy ALTER TABLE makes. The rows here are inserted out of
 * that order, so each statement's outcome tells the two apart.
 *
 * @requires extension pdo_mysql
 */
#[CoversNothing]
#[Large]
final class ClusteredRowOrderTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function providerStatements(): iterable
    {
        $checked = ['CREATE TABLE t (id INT PRIMARY KEY, b INT, c INT, CONSTRAINT cb CHECK (b > 0), CONSTRAINT cc CHECK (c > 0))', 'INSERT INTO t VALUES (3, 1, 1), (1, 1, 1), (2, 1, 1)'];
        $keyed = ['CREATE TABLE t (id INT PRIMARY KEY, b INT)', 'INSERT INTO t VALUES (2, 20), (3, 30), (1, 10)'];
        $moved = [...$keyed, 'UPDATE t SET id = 10 WHERE id = 1'];
        $unchecked = ['CREATE TABLE t (id INT PRIMARY KEY, b INT, c INT)', 'INSERT INTO t VALUES (3, -1, 1), (1, 1, -1), (2, 1, 1)'];
        $text = ['CREATE TABLE t (k VARCHAR(10) PRIMARY KEY, c INT, CONSTRAINT cc CHECK (c > 0), CONSTRAINT cd CHECK (c < 100))', "INSERT INTO t VALUES ('a', 1), ('C', 1), ('B', 1)"];
        $composite = ['CREATE TABLE t (a INT, b INT, c INT, PRIMARY KEY (b, a), CONSTRAINT cc CHECK (c > 0), CONSTRAINT cd CHECK (c < 100))', 'INSERT INTO t VALUES (1, 2, 1), (2, 1, 1), (3, 1, 1)'];
        $unique = ['CREATE TABLE t (j INT NULL, k INT NOT NULL, b INT, c INT, UNIQUE KEY uj (j), UNIQUE KEY uk (k))', 'INSERT INTO t VALUES (1, 3, -1, 1), (2, 1, 1, -1), (3, 2, 1, 1)'];
        $unkeyed = ['CREATE TABLE t (k INT, b INT, c INT)', 'INSERT INTO t VALUES (3, -1, 1), (1, 1, -1), (2, 1, 1)'];

        yield 'primary key: the first row refused is the first in key order' => [$checked, 'UPDATE t SET b = IF(id = 3, -1, b), c = IF(id = 1, -1, c)', "Check constraint 'cc' is violated"];
        yield 'primary key: the other row first in key order' => [$checked, 'UPDATE t SET b = IF(id = 1, -1, b), c = IF(id = 3, -1, c)', "Check constraint 'cb' is violated"];
        yield 'primary key: id + 1 takes the key of the next row' => [$keyed, 'UPDATE t SET id = id + 1', "Duplicate entry '2' for key"];
        yield 'primary key: id - 1 frees each key before it is taken' => [$keyed, 'UPDATE t SET id = id - 1', ''];
        yield 'primary key: UPDATE ... LIMIT keeps the first rows in key order' => [$keyed, 'UPDATE t SET b = 0 LIMIT 2', ''];
        yield 'primary key: UPDATE ... LIMIT of an aliased table' => [$keyed, 'UPDATE t AS x SET x.b = 0 WHERE x.b > 15 LIMIT 1', ''];
        yield 'primary key: DELETE ... LIMIT removes the first rows in key order' => [$keyed, 'DELETE FROM t LIMIT 2', ''];
        yield 'primary key: a row moves with its key' => [$moved, 'UPDATE t SET b = 0 LIMIT 1', ''];
        yield 'primary key: a row moves with its key, for DELETE' => [$moved, 'DELETE FROM t WHERE b > 0 LIMIT 2', ''];
        yield 'primary key: ALTER TABLE copies in key order' => [$unchecked, 'ALTER TABLE t ADD CONSTRAINT cb CHECK (b > 0), ADD CONSTRAINT cc CHECK (c > 0)', "Check constraint 'cc' is violated"];
        yield 'primary key: ALTER TABLE numbers an AUTO_INCREMENT column in key order' => [$keyed, 'ALTER TABLE t ADD COLUMN n INT AUTO_INCREMENT UNIQUE', ''];
        yield 'primary key: compared by its collation' => [$text, "UPDATE t SET c = CASE k WHEN 'C' THEN -1 WHEN 'B' THEN 200 ELSE c END", "Check constraint 'cd' is violated"];
        yield 'primary key: compared by its collation, for LIMIT' => [$text, 'UPDATE t SET c = 50 LIMIT 2', ''];
        yield 'primary key: ordered by its columns in key order' => [$composite, 'UPDATE t SET c = CASE a WHEN 1 THEN -1 WHEN 3 THEN 200 ELSE c END', "Check constraint 'cd' is violated"];
        yield 'primary key: ordered by its columns in key order, for LIMIT' => [$composite, 'DELETE FROM t LIMIT 1', ''];
        yield 'unique NOT NULL key: DELETE ... LIMIT' => [$unique, 'DELETE FROM t LIMIT 1', ''];
        yield 'unique NOT NULL key: ALTER TABLE' => [$unique, 'ALTER TABLE t ADD CONSTRAINT cb CHECK (b > 0), ADD CONSTRAINT cc CHECK (c > 0)', "Check constraint 'cc' is violated"];
        yield 'unique NOT NULL key: ALTER TABLE numbers an AUTO_INCREMENT column' => [$unique, 'ALTER TABLE t ADD COLUMN n INT AUTO_INCREMENT PRIMARY KEY', ''];
        yield 'no key: DELETE ... LIMIT keeps insertion order' => [$unkeyed, 'DELETE FROM t LIMIT 1', ''];
        yield 'no key: ALTER TABLE keeps insertion order' => [$unkeyed, 'ALTER TABLE t ADD CONSTRAINT cb CHECK (b > 0), ADD CONSTRAINT cc CHECK (c > 0)', "Check constraint 'cb' is violated"];
        yield 'no key: ALTER TABLE numbers an AUTO_INCREMENT column in insertion order' => [$unkeyed, 'ALTER TABLE t ADD COLUMN n INT AUTO_INCREMENT PRIMARY KEY', ''];
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerStatements')]
    public function testZtdMeetsTheRowsInTheOrderMySqlDoes(array $setup, string $sql, string $refusal): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $nativeDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $ztdDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $native->exec(sprintf('CREATE DATABASE `%s`', $nativeDatabase));
        $native->exec(sprintf('USE `%s`', $nativeDatabase));
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw->exec(sprintf('CREATE DATABASE `%s`', $ztdDatabase));
        $raw->exec(sprintf('USE `%s`', $ztdDatabase));

        try {
            array_map(static fn (string $statement): int|false => $native->exec($statement), $setup);
            $nativeCount = $refusal === '' ? $native->exec($sql) : false;
            $nativeRefusal = $refusal === '' ? '' : Failure::of($native, $sql);
            $expectedRows = PostgreSqlParity::outcome($native, 'SELECT * FROM t');

            $ztd = ZtdPdo::fromPdo($raw);
            array_map(static fn (string $statement): int|false => $ztd->exec($statement), $setup);
            $ztdCount = $refusal === '' ? $ztd->exec($sql) : false;
            $ztdRefusal = $refusal === '' ? '' : Failure::of($ztd, $sql);
            $actualRows = PostgreSqlParity::outcome($ztd, 'SELECT * FROM t');
        } finally {
            $native->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $nativeDatabase));
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $ztdDatabase));
        }

        self::assertStringContainsString($refusal, $nativeRefusal);
        self::assertStringContainsString($refusal, $ztdRefusal);
        if ($nativeCount !== false && !str_starts_with($sql, 'ALTER')) {
            self::assertSame($nativeCount, $ztdCount);
        }
        self::assertSame($expectedRows, $actualRows);
    }
}
