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
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 */
#[CoversNothing]
#[Large]
final class ConstraintParityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providerStatements(): iterable
    {
        yield '#515 UPDATE to NULL in a NOT NULL column' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET name = NULL WHERE id = 2'];
        yield '#515 UPDATE onto a UNIQUE value another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE t SET email = 'a@example.com' WHERE id = 2"];
        yield '#515 UPDATE onto a primary key another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET id = 1 WHERE id = 2'];
        yield 'UPDATE shifting keys up collides with a row not yet updated' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET id = id + 1'];
        yield 'UPDATE shifting keys up from the last row never collides' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET id = id + 1 ORDER BY id DESC'];
        yield 'UPDATE shifting keys down never collides' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET id = id - 1'];
        yield 'UPDATE swapping UNIQUE values is checked row by row' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE t SET email = CASE id WHEN 1 THEN 'b@example.com' WHEN 2 THEN 'a@example.com' ELSE email END"];
        yield 'UPDATE to NULL in a UNIQUE column' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET email = NULL'];
        yield 'UPDATE IGNORE leaves the rows that would repeat a key' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE IGNORE t SET email = 'a@example.com' WHERE id >= 2"];
        yield 'multi-table UPDATE onto a UNIQUE value another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t t1 JOIN t t2 ON t2.id = t1.id + 1 SET t1.email = t2.email'];
        yield '#528 ON DUPLICATE KEY UPDATE onto a primary key another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON DUPLICATE KEY UPDATE id = 2"];
        yield '#528 ON DUPLICATE KEY UPDATE to NULL in a NOT NULL column' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON DUPLICATE KEY UPDATE name = NULL"];
        yield '#528 ON DUPLICATE KEY UPDATE onto a UNIQUE value another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON DUPLICATE KEY UPDATE email = 'b@example.com'"];
        yield 'INSERT IGNORE ... ON DUPLICATE KEY UPDATE leaves an update that would repeat a key' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT IGNORE INTO t (id, name, email) VALUES (1, 'x', 'x') ON DUPLICATE KEY UPDATE email = 'b@example.com'"];
        yield '#337 INSERT SELECT repeating a primary key' => [
            'CREATE TABLE temporal_types (id INT PRIMARY KEY, col_date DATE, col_time TIME, col_datetime DATETIME, col_timestamp TIMESTAMP NULL, col_year INT)',
            "INSERT INTO temporal_types (id, col_date, col_time, col_datetime, col_timestamp, col_year) VALUES (1, '2000-01-01', '01:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', 2000), (2, '2000-01-01', '01:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', 2000), (3, '2000-01-01', '01:00:00', '2000-01-01 00:00:00', '2000-01-01 00:00:00', 2000)",
            "INSERT INTO `temporal_types` (`id`, `col_date`, `col_time`, `col_datetime`, `col_timestamp`, `col_year`) SELECT 1, '2013-02-21', '21:40:57', '2019-12-07 02:30:46', '2019-05-10 19:39:04', 44",
        ];
        yield '#337 INSERT VALUES repeating a primary key' => [
            'CREATE TABLE basic (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL, email VARCHAR(255), status VARCHAR(50))',
            "INSERT INTO basic (id, name, email, status) VALUES (1, 'a', 'a', 's'), (2, 'b', 'b', 's'), (3, 'c', 'c', 's')",
            "INSERT INTO `basic` (`id`, `name`, `email`, `status`) VALUES (2, 'exgo', 'pohc', 'yssj')",
        ];
        yield '#338 INSERT VALUES repeating a primary key of a string table' => [
            "CREATE TABLE string_types (id INT PRIMARY KEY, col_char CHAR(10), col_varchar VARCHAR(255), col_text TEXT, col_enum ENUM('a','b','c'), col_set SET('x','y','z'))",
            "INSERT INTO string_types (id, col_char, col_varchar, col_text, col_enum, col_set) VALUES (1, 'a', 'a', 'a', 'a', 'x'), (2, 'a', 'a', 'a', 'a', 'x'), (3, 'a', 'a', 'a', 'a', 'x')",
            "INSERT INTO `string_types` (`id`, `col_char`, `col_varchar`, `col_text`, `col_enum`, `col_set`) VALUES (3, 'dagf', 'pgic', 'iaas', 'c', 'y,x')",
        ];
        yield '#338 INSERT VALUES repeating a primary key of a JSON table' => [
            'CREATE TABLE json_type (id INT PRIMARY KEY, col_json JSON)',
            "INSERT INTO json_type (id, col_json) VALUES (1, '{}'), (2, '{}'), (3, '{}')",
            "INSERT INTO `json_type` (`id`, `col_json`) VALUES (2, '{\"ullam\":\"aut\"}')",
        ];
        yield '#338 INSERT VALUES repeating a primary key of a nullable table' => [
            'CREATE TABLE nullable_heavy (id INT PRIMARY KEY, col_varchar VARCHAR(255), col_int INT, col_decimal DECIMAL(10,2), col_date DATE)',
            'INSERT INTO nullable_heavy (id) VALUES (1), (2), (3)',
            "INSERT INTO `nullable_heavy` (`id`, `col_varchar`, `col_int`, `col_decimal`, `col_date`) VALUES (1, 'jbpc', 83, 7026.73, '2018-03-17')",
        ];
        yield '#415 INSERT VALUES repeating a primary key of a numeric table' => [
            'CREATE TABLE numeric_types (id INT PRIMARY KEY, col_tinyint TINYINT, col_smallint SMALLINT, col_int INT, col_bigint BIGINT, col_float FLOAT, col_double DOUBLE, col_decimal DECIMAL(10,2))',
            'INSERT INTO numeric_types (id, col_tinyint) VALUES (1, 1), (2, 1), (3, 1)',
            'INSERT INTO `numeric_types` (`id`, `col_tinyint`, `col_smallint`, `col_int`, `col_bigint`, `col_float`, `col_double`, `col_decimal`) VALUES (3, 6, 90, 100, 43, -760.1969, 775.4366, 4714.36)',
        ];
        yield '#417 INSERT SELECT repeating a primary key of a string table' => [
            "CREATE TABLE string_types (id INT PRIMARY KEY, col_char CHAR(10), col_varchar VARCHAR(255), col_text TEXT, col_enum ENUM('a','b','c'), col_set SET('x','y','z'))",
            "INSERT INTO string_types (id, col_char, col_varchar, col_text, col_enum, col_set) VALUES (1, 'a', 'a', 'a', 'a', 'x'), (2, 'a', 'a', 'a', 'a', 'x'), (3, 'a', 'a', 'a', 'a', 'x')",
            "INSERT INTO `string_types` (`id`, `col_char`, `col_varchar`, `col_text`, `col_enum`, `col_set`) SELECT 1, 'wvld', 'ovfr', 'qtwf', 'b', 'y,x'",
        ];
        yield '#426 INSERT VALUES repeating a primary key with a SET value' => [
            "CREATE TABLE string_types (id INT PRIMARY KEY, col_char CHAR(10), col_varchar VARCHAR(255), col_text TEXT, col_enum ENUM('a','b','c'), col_set SET('x','y','z'))",
            "INSERT INTO string_types (id, col_char, col_varchar, col_text, col_enum, col_set) VALUES (1, 'a', 'a', 'a', 'a', 'x'), (2, 'a', 'a', 'a', 'a', 'x'), (3, 'a', 'a', 'a', 'a', 'x')",
            "INSERT INTO `string_types` (`id`, `col_char`, `col_varchar`, `col_text`, `col_enum`, `col_set`) VALUES (2, 'akwn', 'rhch', 'pumo', 'b', 'x,z,y')",
        ];
        yield '#427 INSERT VALUES repeating the first primary key' => [
            'CREATE TABLE basic (id INT PRIMARY KEY, name VARCHAR(255) NOT NULL, email VARCHAR(255), status VARCHAR(50))',
            "INSERT INTO basic (id, name, email, status) VALUES (1, 'a', 'a', 's'), (2, 'b', 'b', 's'), (3, 'c', 'c', 's')",
            "INSERT INTO `basic` (`id`, `name`, `email`, `status`) VALUES (1, 'ygbf', 'gmdt', 'xsbu')",
        ];
        yield '#454 INSERT SELECT repeating a primary key with a SET value' => [
            "CREATE TABLE string_types (id INT PRIMARY KEY, col_char CHAR(10), col_varchar VARCHAR(255), col_text TEXT, col_enum ENUM('a','b','c'), col_set SET('x','y','z'))",
            "INSERT INTO string_types (id, col_char, col_varchar, col_text, col_enum, col_set) VALUES (1, 'a', 'a', 'a', 'a', 'x'), (2, 'a', 'a', 'a', 'a', 'x'), (3, 'a', 'a', 'a', 'a', 'x')",
            "INSERT INTO `string_types` (`id`, `col_char`, `col_varchar`, `col_text`, `col_enum`, `col_set`) SELECT 2, 'vbuf', 'zhnk', 'wvhp', 'b', 'y,z'",
        ];
    }

    #[DataProvider('providerStatements')]
    public function testZtdAgreesWithMySql(string $table, string $rows, string $sql): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $name = (string) preg_replace('/^CREATE TABLE (\w+).*$/s', '$1', $table);
        $nativeDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $ztdDatabase = 'ztd_' . bin2hex(random_bytes(8));
        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $native->exec(sprintf('CREATE DATABASE `%s`', $nativeDatabase));
        $native->exec(sprintf('USE `%s`', $nativeDatabase));
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $raw->exec(sprintf('CREATE DATABASE `%s`', $ztdDatabase));
        $raw->exec(sprintf('USE `%s`', $ztdDatabase));

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = PostgreSqlParity::outcome($native, $sql);
            $expectedRows = PostgreSqlParity::rows($native, 'SELECT * FROM ' . $name);

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = PostgreSqlParity::outcome($ztd, $sql, $expected[0] === 'changed');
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
}
