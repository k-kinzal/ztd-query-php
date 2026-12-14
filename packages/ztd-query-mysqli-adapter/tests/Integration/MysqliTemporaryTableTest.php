<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use JsonException;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliTemporaryTableTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, list<string>, string, string, int}>
     */
    public static function providerRefusedStatements(): iterable
    {
        $cases = [
            'DROP TEMPORARY TABLE of a base table' => [[], 'DROP TEMPORARY TABLE users', 'SELECT COUNT(*) FROM users', 2],
            'DROP TEMPORARY TABLE of a table the session created' => [['CREATE TABLE t2 (id INT)'], 'DROP TEMPORARY TABLE t2', 'SELECT COUNT(*) FROM t2', 0],
            'DROP TEMPORARY TABLE of a base table copied from a temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'CREATE TABLE t5 LIKE t3'], 'DROP TEMPORARY TABLE t5', 'SELECT COUNT(*) FROM t5', 0],
            'DROP TEMPORARY TABLE of a temporary table and a base table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE t3, users', 'SELECT COUNT(*) FROM t3', 0],
            'DROP TEMPORARY TABLE of a base table after a rollback' => [['CREATE TABLE t2 (id INT)', 'START TRANSACTION', 'INSERT INTO t2 VALUES (1)', 'ROLLBACK'], 'DROP TEMPORARY TABLE t2', 'SELECT COUNT(*) FROM t2', 0],
        ];
        foreach ($cases as $name => $case) {
            yield "{$name} (MySQL)" => [false, ...$case];
            yield "{$name} (ZTD)" => [true, ...$case];
        }
    }

    /**
     * @return iterable<string, array{bool, list<string>, string, string}>
     */
    public static function providerDroppedTables(): iterable
    {
        $cases = [
            'DROP TEMPORARY TABLE of a temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary copy of a table' => [['CREATE TEMPORARY TABLE t3 LIKE users'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary table created from a query' => [['CREATE TEMPORARY TABLE t3 AS SELECT id FROM users'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a renamed temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'ALTER TABLE t3 RENAME TO t4'], 'DROP TEMPORARY TABLE t4', 't4'],
            'DROP TEMPORARY TABLE of an altered temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'ALTER TABLE t3 ADD COLUMN v INT'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary table after a rollback' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'START TRANSACTION', 'INSERT INTO t3 VALUES (1)', 'ROLLBACK'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE of a temporary table after a rollback to a savepoint' => [['CREATE TEMPORARY TABLE t3 (id INT)', 'START TRANSACTION', 'SAVEPOINT s', 'INSERT INTO t3 VALUES (1)', 'ROLLBACK TO SAVEPOINT s', 'COMMIT'], 'DROP TEMPORARY TABLE t3', 't3'],
            'DROP TEMPORARY TABLE IF EXISTS of a temporary table and a base table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE IF EXISTS t3, users', 't3'],
            'DROP TABLE of a temporary table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TABLE t3', 't3'],
        ];
        foreach ($cases as $name => $case) {
            yield "{$name} (MySQL)" => [false, ...$case];
            yield "{$name} (ZTD)" => [true, ...$case];
        }
    }

    /**
     * @return iterable<string, array{bool, list<string>, string, string, int}>
     */
    public static function providerKeptTables(): iterable
    {
        $cases = [
            'DROP TEMPORARY TABLE IF EXISTS of a base table' => [[], 'DROP TEMPORARY TABLE IF EXISTS users', 'SELECT COUNT(*) FROM users', 2],
            'DROP TEMPORARY TABLE IF EXISTS of a table the session created' => [['CREATE TABLE t2 (id INT)'], 'DROP TEMPORARY TABLE IF EXISTS t2', 'SELECT COUNT(*) FROM t2', 0],
            'DROP TEMPORARY TABLE IF EXISTS of a temporary table and a base table' => [['CREATE TEMPORARY TABLE t3 (id INT)'], 'DROP TEMPORARY TABLE IF EXISTS t3, users', 'SELECT COUNT(*) FROM users', 2],
        ];
        foreach ($cases as $name => $case) {
            yield "{$name} (MySQL)" => [false, ...$case];
            yield "{$name} (ZTD)" => [true, ...$case];
        }
    }

    /**
     * Sequences that use a temporary table of the name of another table. Each starts from the base table `users`
     * holding (1, 'a') and (2, 'b').
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function providerHidingSequences(): iterable
    {
        yield 'a temporary table hides the table and DROP TABLE drops it first' => [[
            'CREATE TEMPORARY TABLE users (id INT)',
            'SELECT * FROM users',
            'INSERT INTO users VALUES (5)',
            'SELECT * FROM users',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
            'DROP TABLE users',
            'SELECT * FROM users',
        ]];
        yield 'DROP TEMPORARY TABLE drops the temporary table and keeps the table it hid' => [[
            'CREATE TEMPORARY TABLE users (id INT, v INT)',
            'INSERT INTO users VALUES (5, 6)',
            'DROP TEMPORARY TABLE users',
            'SELECT * FROM users ORDER BY id',
            'DROP TEMPORARY TABLE users',
            'DROP TEMPORARY TABLE IF EXISTS users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'only a table of the same kind takes the name' => [[
            'CREATE TEMPORARY TABLE users (id INT)',
            'CREATE TABLE users (id INT)',
            'CREATE TEMPORARY TABLE users (id INT)',
            'CREATE TEMPORARY TABLE IF NOT EXISTS users (id INT)',
            'CREATE TABLE IF NOT EXISTS users (id INT)',
            'SELECT * FROM users',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'a table created under a temporary table of its name stays hidden' => [[
            'CREATE TEMPORARY TABLE t (id INT)',
            'CREATE TABLE t (id INT, v INT)',
            'INSERT INTO t VALUES (7)',
            'SELECT * FROM t',
            'DROP TABLE t',
            'SELECT id, v FROM t',
            'INSERT INTO t VALUES (8, 9)',
            'SELECT id, v FROM t',
            'DROP TABLE t',
            'SELECT * FROM t',
        ]];
        yield 'a table created LIKE another under a temporary table of its name' => [[
            'CREATE TEMPORARY TABLE t (id INT)',
            'CREATE TABLE t LIKE users',
            'CREATE TABLE t LIKE users',
            'DROP TABLE t',
            'SELECT id, name FROM t',
        ]];
        yield 'a table created from a query under a temporary table of its name' => [[
            'CREATE TEMPORARY TABLE t (id INT)',
            'CREATE TABLE t AS SELECT id, name FROM users',
            'SELECT * FROM t',
            'DROP TABLE t',
            'SELECT * FROM t ORDER BY id',
        ]];
        yield 'rows written to the temporary table leave the hidden table as it was' => [[
            'CREATE TEMPORARY TABLE users AS SELECT id FROM users WHERE id = 1',
            'SELECT * FROM users',
            'UPDATE users SET id = 10',
            'INSERT INTO users VALUES (3)',
            'DELETE FROM users WHERE id = 10',
            'SELECT * FROM users ORDER BY id',
            'TRUNCATE TABLE users',
            'SELECT * FROM users',
            'DROP TEMPORARY TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'REPLACE and INSERT ... ON DUPLICATE KEY UPDATE write to the temporary table' => [[
            'CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, name VARCHAR(255))',
            "REPLACE INTO users VALUES (1, 'z')",
            "INSERT INTO users VALUES (1, 'y') ON DUPLICATE KEY UPDATE name = 'x'",
            'SELECT * FROM users',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'a temporary table copied LIKE the table it hides' => [[
            'CREATE TEMPORARY TABLE users LIKE users',
            'CREATE TEMPORARY TABLE users (id INT, v INT)',
            'CREATE TABLE copy1 LIKE users',
            'SELECT id, v FROM copy1',
            'CREATE TEMPORARY TABLE copy2 LIKE users',
            'SELECT id, v FROM copy2',
        ]];
        yield 'ALTER TABLE changes the temporary table only' => [[
            'CREATE TEMPORARY TABLE users (id INT)',
            'ALTER TABLE users ADD COLUMN v INT',
            'INSERT INTO users VALUES (3, 4)',
            'SELECT * FROM users',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'renaming the temporary table puts back the table it hid' => [[
            'CREATE TEMPORARY TABLE users (id INT)',
            'INSERT INTO users VALUES (9)',
            'ALTER TABLE users RENAME TO moved',
            'SELECT * FROM users ORDER BY id',
            'SELECT * FROM moved',
            'DROP TEMPORARY TABLE moved',
            'SELECT * FROM moved',
        ]];
        yield 'a temporary table renamed to the name of a table hides it' => [[
            'CREATE TEMPORARY TABLE scratch (id INT)',
            'INSERT INTO scratch VALUES (9)',
            'ALTER TABLE scratch RENAME TO users',
            'SELECT * FROM users',
            'SELECT * FROM scratch',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'a temporary table renamed to the name of a temporary table' => [[
            'CREATE TEMPORARY TABLE a1 (id INT)',
            'CREATE TEMPORARY TABLE users (id INT)',
            'ALTER TABLE a1 RENAME TO users',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'a table renamed to the name of a temporary table stays hidden' => [[
            'CREATE TEMPORARY TABLE t (id INT)',
            'CREATE TABLE base2 (id INT, v INT)',
            'INSERT INTO base2 VALUES (1, 2)',
            'ALTER TABLE base2 RENAME TO t',
            'SELECT * FROM t',
            'SELECT * FROM base2',
            'DROP TABLE t',
            'SELECT * FROM t',
        ]];
        yield 'a temporary table of the name of a dropped table' => [[
            'DROP TABLE users',
            'CREATE TEMPORARY TABLE users (id INT)',
            'INSERT INTO users VALUES (4)',
            'SELECT * FROM users',
            'DROP TABLE users',
            'SELECT * FROM users',
        ]];
        yield 'a foreign key refers to the table a temporary table hides' => [[
            'CREATE TABLE orders (id INT PRIMARY KEY, user_id INT, FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)',
            'INSERT INTO orders VALUES (10, 1), (11, 2)',
            'CREATE TEMPORARY TABLE users (id INT PRIMARY KEY)',
            'INSERT INTO orders VALUES (12, 2)',
            'INSERT INTO orders VALUES (13, 3)',
            'INSERT INTO users VALUES (1), (3)',
            'DELETE FROM users WHERE id = 1',
            'SELECT * FROM orders ORDER BY id',
            'DROP TEMPORARY TABLE users',
            'DELETE FROM users WHERE id = 1',
            'SELECT * FROM orders ORDER BY id',
        ]];
        yield 'a foreign key cascades into the table a temporary table hides' => [[
            'CREATE TABLE orders (id INT PRIMARY KEY, user_id INT, FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE)',
            'INSERT INTO orders VALUES (10, 1), (11, 2)',
            'CREATE TEMPORARY TABLE orders (id INT)',
            'INSERT INTO orders VALUES (99)',
            'DELETE FROM users WHERE id = 1',
            'SELECT * FROM orders',
            'DROP TEMPORARY TABLE orders',
            'SELECT * FROM orders ORDER BY id',
        ]];
        yield 'a foreign key added to a table refers to the table a temporary table hides' => [[
            'CREATE TABLE orders (id INT PRIMARY KEY, user_id INT)',
            'INSERT INTO orders VALUES (10, 1)',
            'CREATE TEMPORARY TABLE users (id INT PRIMARY KEY)',
            'ALTER TABLE orders ADD FOREIGN KEY (user_id) REFERENCES users (id)',
            'INSERT INTO orders VALUES (11, 5)',
            'SELECT * FROM orders ORDER BY id',
        ]];
        yield 'a rollback restores the rows of the temporary table' => [[
            'CREATE TEMPORARY TABLE users (id INT)',
            'INSERT INTO users VALUES (1)',
            'START TRANSACTION',
            'INSERT INTO users VALUES (2)',
            'ROLLBACK',
            'SELECT * FROM users',
            'DROP TEMPORARY TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
        yield 'a rollback to a savepoint restores the rows of the temporary table' => [[
            'CREATE TEMPORARY TABLE users (id INT)',
            'START TRANSACTION',
            'INSERT INTO users VALUES (1)',
            'SAVEPOINT s',
            'INSERT INTO users VALUES (2)',
            'ROLLBACK TO SAVEPOINT s',
            'COMMIT',
            'SELECT * FROM users',
            'DROP TABLE users',
            'SELECT * FROM users ORDER BY id',
        ]];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('providerHidingSequences')]
    public function testTemporaryTableHidesTheTableOfItsNameAsMySqlDoes(array $statements): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);

        self::assertSame(self::transcript($endpoint, $statements, false), self::transcript($endpoint, $statements, true));
    }

    /**
     * Runs the statements in a database of their own, natively or through ZTD, and returns what each returned: its
     * rows, `ok`, or the error code MySQL reports.
     *
     * @param list<string> $statements
     *
     * @return list<string>
     *
     * @throws JsonException
     */
    private static function transcript(Endpoint $endpoint, array $statements, bool $ztd): array
    {
        $database = 'ztd_hide_' . bin2hex(random_bytes(4));
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, null, $endpoint->port);
        $raw->query("CREATE DATABASE `{$database}`");
        $raw->select_db($database);
        try {
            $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
            $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
            $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
            $transcript = [];
            foreach ($statements as $sql) {
                try {
                    $result = $connection->query($sql);
                    $outcome = $result instanceof mysqli_result ? json_encode($result->fetch_all(), JSON_THROW_ON_ERROR) : 'ok';
                } catch (mysqli_sql_exception $exception) {
                    $outcome = 'error ' . $exception->getCode();
                }
                $transcript[] = "{$sql} => {$outcome}";
            }

            return $transcript;
        } finally {
            $raw->query("DROP DATABASE `{$database}`");
            $raw->close();
        }
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerRefusedStatements')]
    public function testDropTemporaryTableRefusesATableThatIsNotTemporaryAndKeepsIt(bool $ztd, array $setup, string $sql, string $check, int $count): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
        $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
        try {
            array_map(static fn (string $statement): mysqli_result|bool => $connection->query($statement), $setup);
            $this->expectException(mysqli_sql_exception::class);
            $this->expectExceptionCode(1051);

            $connection->query($sql);
        } finally {
            $result = $connection->query($check);
            $raw->query('DROP TABLE IF EXISTS users, t2, t5');
            $raw->close();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertEquals([$count], $result->fetch_row());
        }
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerDroppedTables')]
    public function testDropTemporaryTableDropsATemporaryTable(bool $ztd, array $setup, string $sql, string $table): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
        $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
        try {
            array_map(static fn (string $statement): mysqli_result|bool => $connection->query($statement), $setup);
            $connection->query($sql);

            $this->expectExceptionMessage("Table '{$endpoint->database}.{$table}' doesn't exist");

            $connection->query("SELECT COUNT(*) FROM {$table}");
        } finally {
            $raw->query('DROP TABLE IF EXISTS users, t2, t5');
            $raw->close();
        }
    }

    /**
     * @param list<string> $setup
     */
    #[DataProvider('providerKeptTables')]
    public function testDropTemporaryTableIfExistsKeepsATableThatIsNotTemporary(bool $ztd, array $setup, string $sql, string $check, int $count): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $raw = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $raw->query('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(255))');
        $connection = $ztd ? ZtdMysqli::fromMysqli($raw) : $raw;
        $connection->query("INSERT INTO users VALUES (1, 'a'), (2, 'b')");
        try {
            array_map(static fn (string $statement): mysqli_result|bool => $connection->query($statement), $setup);
            $connection->query($sql);
            $result = $connection->query($check);

            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertEquals([$count], $result->fetch_row());
        } finally {
            $raw->query('DROP TABLE IF EXISTS users, t2, t5');
            $raw->close();
        }
    }
}
