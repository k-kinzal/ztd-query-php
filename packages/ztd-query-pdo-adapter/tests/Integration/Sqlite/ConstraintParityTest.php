<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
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
        yield 'UPDATE shifting keys down never collides' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET id = id - 1'];
        yield 'UPDATE shifting keys clear of each other' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET id = id * 10 WHERE id > 1'];
        yield 'UPDATE swapping UNIQUE values is checked row by row' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE t SET email = CASE id WHEN 1 THEN 'b@example.com' WHEN 2 THEN 'a@example.com' ELSE email END"];
        yield 'UPDATE to NULL in a UNIQUE column' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE t SET email = NULL'];
        yield 'UPDATE OR IGNORE leaves the rows that would repeat a key' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE OR IGNORE t SET email = 'a@example.com' WHERE id >= 2"];
        yield 'UPDATE OR IGNORE leaves the row that would hold a NULL' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE OR IGNORE t SET name = NULL WHERE id = 2'];
        yield 'UPDATE OR REPLACE deletes the row it collides with' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE OR REPLACE t SET email = 'a@example.com' WHERE id = 2"];
        yield 'UPDATE OR REPLACE of a key onto another row' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE OR REPLACE t SET id = id + 1'];
        yield 'UPDATE OR REPLACE to NULL in a NOT NULL column without a default' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", 'UPDATE OR REPLACE t SET name = NULL WHERE id = 2'];
        yield 'UPDATE OR FAIL onto a UNIQUE value another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "UPDATE OR FAIL t SET email = 'a@example.com' WHERE id = 3"];
        yield '#528 DO UPDATE onto a primary key another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON CONFLICT (id) DO UPDATE SET id = 2"];
        yield '#528 DO UPDATE to NULL in a NOT NULL column' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON CONFLICT (id) DO UPDATE SET name = NULL"];
        yield '#528 DO UPDATE onto a UNIQUE value another row holds' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'n') ON CONFLICT (id) DO UPDATE SET email = 'b@example.com'"];
        yield '#528 inserted row colliding on a key the target does not name' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (5, 'n', 'a@example.com') ON CONFLICT (id) DO UPDATE SET email = excluded.email"];
        yield 'DO UPDATE resolving a conflict on the key the target names' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (2, 'n', 'a@example.com') ON CONFLICT (email) DO UPDATE SET name = excluded.name"];
        yield 'DO UPDATE of the same row twice' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'x', 'z'), (1, 'y', 'w') ON CONFLICT (id) DO UPDATE SET email = excluded.email"];
        yield 'DO UPDATE with a NULL in the proposed row' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, NULL, 'z') ON CONFLICT (id) DO UPDATE SET name = 'q'"];
        yield 'DO NOTHING colliding on a key the target does not name' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (5, 'n', 'a@example.com') ON CONFLICT (id) DO NOTHING"];
        yield 'DO NOTHING colliding on the primary key when the target is another key' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'n', 'q@example.com') ON CONFLICT (email) DO NOTHING"];
        yield 'DO NOTHING without a target' => ['CREATE TABLE t (id INT PRIMARY KEY, name VARCHAR(50) NOT NULL, email VARCHAR(100) UNIQUE)', "INSERT INTO t (id, name, email) VALUES (1, 'a', 'a@example.com'), (2, 'b', 'b@example.com'), (3, 'c', 'c@example.com')", "INSERT INTO t (id, name, email) VALUES (1, 'x', 'q@example.com'), (5, 'y', 'z') ON CONFLICT DO NOTHING"];
        yield 'INSERT of NULL into the primary key of a rowid table' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT)', "INSERT INTO t (id, name) VALUES (1, 'a')", "INSERT INTO t (id, name) VALUES (NULL, 'b')"];
        yield 'UPDATE to NULL in the primary key of a rowid table' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT)', "INSERT INTO t (id, name) VALUES (1, 'a')", 'UPDATE t SET id = NULL WHERE id = 1'];
        yield 'INSERT of NULL into the primary key of a STRICT table' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT) STRICT', "INSERT INTO t (id, name) VALUES (1, 'a')", "INSERT INTO t (id, name) VALUES (NULL, 'b')"];
        yield 'UPDATE to NULL in the primary key of a WITHOUT ROWID table' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT) WITHOUT ROWID', "INSERT INTO t (id, name) VALUES (1, 'a')", 'UPDATE t SET id = NULL WHERE id = 1'];
    }

    #[DataProvider('providerStatements')]
    public function testZtdAgreesWithSqlite(string $table, string $rows, string $sql): void
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        $native = new PDO('sqlite::memory:', null, null, $options);
        $native->exec($table);
        $native->exec($rows);
        $expected = PostgreSqlParity::outcome($native, $sql);
        $expectedRows = PostgreSqlParity::rows($native, 'SELECT * FROM t');

        $raw = new PDO('sqlite::memory:', null, null, $options);
        $raw->exec($table);
        $ztd = ZtdPdo::fromPdo($raw);
        $ztd->exec($rows);
        $actual = PostgreSqlParity::outcome($ztd, $sql, $expected[0] === 'changed');
        $actualRows = PostgreSqlParity::rows($ztd, 'SELECT * FROM t');

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
        self::assertSame([], PostgreSqlParity::rows($raw, 'SELECT * FROM t'));
    }
}
