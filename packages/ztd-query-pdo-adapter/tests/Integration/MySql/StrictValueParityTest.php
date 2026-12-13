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
use Tests\Fake\PostgreSqlParity;
use Tests\Fake\Refusal;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 */
#[CoversNothing]
#[Large]
final class StrictValueParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function providerWrites(): iterable
    {
        $strict = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';
        $lenient = 'NO_ENGINE_SUBSTITUTION';
        $table = 'CREATE TABLE t (id INT PRIMARY KEY, ti TINYINT, tu TINYINT UNSIGNED, i INT, y YEAR, v VARCHAR(3), c CHAR(3), d DATE, dt DATETIME, tm TIME, n DECIMAL(5,2), b BIT(3), f FLOAT, j JSON)';
        $rows = "INSERT INTO t (id, ti, i, y, v, d) VALUES (1, 1, 1, 2000, 'a', '2000-01-01'), (2, 2, 2, 2001, 'b', '2001-01-01')";
        $temporal = 'CREATE TABLE temporal_types (id INT PRIMARY KEY, col_date DATE, col_time TIME, col_datetime DATETIME, col_timestamp TIMESTAMP NULL, col_year YEAR)';
        $temporalRows = "INSERT INTO temporal_types VALUES (1, '2000-01-01', '01:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', 2000), (2, '2000-01-01', '01:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', 2000)";
        yield '#455 INSERT of a YEAR out of range' => [$strict, $temporal, $temporalRows, "INSERT INTO `temporal_types` (`id`, `col_date`, `col_time`, `col_datetime`, `col_timestamp`, `col_year`) VALUES (27, '1992-10-30', '02:08:27', '2019-01-03 13:43:38', '2019-09-30 16:33:07', 100)"];
        yield '#416 UPDATE of a YEAR out of range' => [$strict, $temporal, $temporalRows, 'UPDATE `temporal_types` SET `col_year` = 100 WHERE `id` = 2'];
        $writes = [
            'INSERT INTO t (id, y) VALUES (3, 100)',
            'INSERT INTO t (id, y) VALUES (3, 2156)',
            'INSERT INTO t (id, ti) VALUES (3, 300)',
            'INSERT INTO t (id, ti) VALUES (3, -300)',
            'INSERT INTO t (id, tu) VALUES (3, -1)',
            "INSERT INTO t (id, i) VALUES (3, '1.6')",
            "INSERT INTO t (id, i) VALUES (3, '12abc')",
            "INSERT INTO t (id, i) VALUES (3, 'abc')",
            "INSERT INTO t (id, v) VALUES (3, 'abcdef')",
            "INSERT INTO t (id, c) VALUES (3, 'abcd')",
            "INSERT INTO t (id, d) VALUES (3, '2019-02-30')",
            "INSERT INTO t (id, d) VALUES (3, '0000-00-00')",
            "INSERT INTO t (id, dt) VALUES (3, '2019-02-28 25:00:00')",
            "INSERT INTO t (id, tm) VALUES (3, '839:00:00')",
            'INSERT INTO t (id, n) VALUES (3, 1234.567)',
            'INSERT INTO t (id, n) VALUES (3, 1.005)',
            'INSERT INTO t (id, b) VALUES (3, 9)',
            'INSERT INTO t (id, f) VALUES (3, 1e39)',
            'INSERT INTO t (id, ti) VALUES (3, 1 / 0)',
            "INSERT INTO t (id, ti) VALUES (3, CAST('abc' AS SIGNED))",
            'INSERT INTO t SET id = 3, ti = 128',
            "INSERT INTO t (id, ti, v) VALUES (3, 1, 'ab'), (4, 2, 'cd')",
            'INSERT INTO t (id, ti) SELECT 3, 300',
            "INSERT INTO t (id, v) SELECT id + 10, CONCAT(v, 'xyz') FROM t WHERE id = 1",
            'REPLACE INTO t (id, ti) VALUES (1, 999)',
            "INSERT IGNORE INTO t (id, ti, v, d) VALUES (3, 300, 'abcdef', '2019-02-30')",
            'UPDATE t SET ti = 300 WHERE id = 1',
            'UPDATE t SET ti = ti + 200',
            "UPDATE t SET i = '1.6', ti = i WHERE id = 1",
            "UPDATE t SET v = CONCAT(v, 'xyzw') WHERE id = 1",
            "UPDATE t SET d = '2019-02-30'",
            'UPDATE IGNORE t SET ti = 1000 WHERE id = 2',
            'UPDATE t AS a JOIN t AS b ON a.id = b.id SET a.ti = b.ti + 500 WHERE a.id = 1',
            'INSERT INTO t (id, ti) VALUES (1, 5) ON DUPLICATE KEY UPDATE ti = ti + 300',
            "INSERT INTO t (id, v) VALUES (2, 'q') ON DUPLICATE KEY UPDATE v = 'toolong'",
            'INSERT INTO t (id, ti) VALUES (2, 50) ON DUPLICATE KEY UPDATE ti = VALUES(ti) * 10',
            'ALTER TABLE t MODIFY y TINYINT',
            'ALTER TABLE t MODIFY d INT',
        ];
        foreach ($writes as $write) {
            yield 'strict: ' . $write => [$strict, $table, $rows, $write];
            yield 'not strict: ' . $write => [$lenient, $table, $rows, $write];
        }
    }

    #[DataProvider('providerWrites')]
    public function testWriteStoresOrRefusesTheValueAsMySqlDoes(string $mode, string $table, string $rows, string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $name = (string) preg_replace('/^CREATE TABLE (\w+).*$/s', '$1', $table);
        $nativeDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $ztdDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $native->exec(sprintf('CREATE DATABASE `%s`', $nativeDatabase));
        $native->exec(sprintf('USE `%s`', $nativeDatabase));
        $native->exec(sprintf("SET SESSION sql_mode = '%s'", $mode));
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw->exec(sprintf('CREATE DATABASE `%s`', $ztdDatabase));
        $raw->exec(sprintf('USE `%s`', $ztdDatabase));
        $raw->exec(sprintf("SET SESSION sql_mode = '%s'", $mode));

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = Refusal::of($native, $sql);
            $expectedRows = PostgreSqlParity::rows($native, 'SELECT * FROM ' . $name);

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = Refusal::of($ztd, $sql);
            $actualRows = PostgreSqlParity::rows($ztd, 'SELECT * FROM ' . $name);
            $physical = PostgreSqlParity::rows($raw, 'SELECT * FROM ' . $name);
        } finally {
            $native->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $nativeDatabase));
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $ztdDatabase));
        }

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
        self::assertSame([], $physical);
    }

    public function testLoadDataLocalStoresTheValuesAsMySqlDoesWithIgnore(): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $database = 'ztd_' . bin2hex(random_bytes(8));
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw->exec(sprintf('CREATE DATABASE `%s`', $database));
        $raw->exec(sprintf('USE `%s`', $database));
        $raw->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $file = tmpfile();
        self::assertIsResource($file);
        fwrite($file, "1\t300\tabcdef\t2019-02-30\n2\t-1\tab\t2019-02-28\n");
        $path = stream_get_meta_data($file)['uri'] ?? null;
        self::assertIsString($path);

        try {
            $raw->exec('CREATE TABLE t (id INT PRIMARY KEY, ti TINYINT, v VARCHAR(3), d DATE)');
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec(sprintf("LOAD DATA LOCAL INFILE '%s' INTO TABLE t", str_replace("'", "''", $path)));
            $rows = PostgreSqlParity::rows($ztd, 'SELECT * FROM t');
            $physical = PostgreSqlParity::rows($raw, 'SELECT * FROM t');
        } finally {
            $raw->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $database));
        }

        self::assertSame([
            '{"id":1,"ti":127,"v":"abc","d":"0000-00-00"}',
            '{"id":2,"ti":-1,"v":"ab","d":"2019-02-28"}',
        ], $rows);
        self::assertSame([], $physical);
    }
}
