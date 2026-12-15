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
use Testcontainers\Testcontainers;
use Tests\Fake\Failure;
use Tests\Fake\Rows;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class MissingDefaultTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function providerStatements(): iterable
    {
        $modes = ['strict' => 'STRICT_TRANS_TABLES', 'not strict' => ''];
        $inserts = [
            'a column left out' => "INSERT INTO people (id, score, born) VALUES (1, 5, '2020-01-01')",
            'every NOT NULL column left out' => 'INSERT INTO people (id) VALUES (1)',
            'DEFAULT in place of the column' => "INSERT INTO people (id, name, score, born) VALUES (1, DEFAULT, 5, '2020-01-01')",
            'INSERT ... SET' => "INSERT INTO people SET id = 1, score = 5, born = '2020-01-01'",
            'several rows' => "INSERT INTO people (id, score, born) VALUES (1, 5, '2020-01-01'), (2, 6, '2020-01-02')",
            'INSERT ... SELECT' => "INSERT INTO people (id, score, born) SELECT 1, 5, '2020-01-01'",
            'INSERT ... SELECT of no rows' => "INSERT INTO people (id, score, born) SELECT 1, 5, '2020-01-01' FROM DUAL WHERE FALSE",
            'an explicit NULL and a column left out' => "INSERT INTO people (id, name, born) VALUES (1, NULL, '2020-01-01')",
            'a column left out and an explicit NULL' => 'INSERT INTO people (id, score, name) VALUES (1, 5, NULL)',
            'a DATE column left out' => "INSERT INTO people (id, name, score) VALUES (1, 'a', 5)",
            'INSERT IGNORE' => "INSERT IGNORE INTO people (id, score, born) VALUES (1, 5, '2020-01-01')",
            'every column given' => "INSERT INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01')",
            'an explicit NULL in one row and DEFAULT in the next' => "INSERT INTO people (id, name, score, born) VALUES (1, NULL, 5, '2020-01-01'), (2, DEFAULT, 6, '2020-01-02')",
            'DEFAULT in one row and an explicit NULL in the next' => "INSERT INTO people (id, name, score, born) VALUES (1, DEFAULT, 5, '2020-01-01'), (2, NULL, 6, '2020-01-02')",
            'an explicit NULL in a later row' => "INSERT INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01'), (2, NULL, 6, '2020-01-02')",
            'INSERT ... SELECT of an explicit NULL' => "INSERT INTO people (id, name, score, born) SELECT 1, NULL, 5, '2020-01-01'",
            'INSERT IGNORE of an explicit NULL' => "INSERT IGNORE INTO people (id, name, score, born) VALUES (1, NULL, 5, '2020-01-01')",
            'ON DUPLICATE KEY UPDATE, a column left out' => "INSERT INTO people (id, score, born) VALUES (1, 5, '2020-01-01') ON DUPLICATE KEY UPDATE score = 7",
            'ON DUPLICATE KEY UPDATE, an explicit NULL in a later row' => "INSERT INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01'), (2, NULL, 6, '2020-01-02') ON DUPLICATE KEY UPDATE score = 7",
        ];
        $replaces = [
            'REPLACE, a column left out' => "REPLACE INTO people (id, score, born) VALUES (1, 5, '2020-01-01')",
            'REPLACE, every NOT NULL column left out' => 'REPLACE INTO people (id) VALUES (1)',
            'REPLACE, DEFAULT in place of the column' => "REPLACE INTO people (id, name, score, born) VALUES (1, DEFAULT, 5, '2020-01-01')",
            'REPLACE ... SET' => "REPLACE INTO people SET id = 1, score = 5, born = '2020-01-01'",
            'REPLACE ... SET with DEFAULT' => "REPLACE INTO people SET id = 1, name = DEFAULT, score = 5, born = '2020-01-01'",
            'REPLACE ... SET with an explicit NULL' => "REPLACE INTO people SET id = 1, name = NULL, score = 5, born = '2020-01-01'",
            'REPLACE, several rows' => "REPLACE INTO people (id, score, born) VALUES (1, 5, '2020-01-01'), (2, 6, '2020-01-02')",
            'REPLACE, DEFAULT in the second row' => "REPLACE INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01'), (2, DEFAULT, 6, '2020-01-02')",
            'REPLACE ... SELECT' => "REPLACE INTO people (id, score, born) SELECT 1, 5, '2020-01-01'",
            'REPLACE ... SELECT of no rows' => "REPLACE INTO people (id, score, born) SELECT 1, 5, '2020-01-01' FROM DUAL WHERE FALSE",
            'REPLACE, an explicit NULL' => "REPLACE INTO people (id, name, score, born) VALUES (1, NULL, 5, '2020-01-01')",
            'REPLACE, an explicit NULL and a column left out' => "REPLACE INTO people (id, name, born) VALUES (1, NULL, '2020-01-01')",
            'REPLACE, a column left out and an explicit NULL' => 'REPLACE INTO people (id, score, name) VALUES (1, 5, NULL)',
            'REPLACE, a DATE column left out' => "REPLACE INTO people (id, name, score) VALUES (1, 'a', 5)",
            'REPLACE, every column given' => "REPLACE INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01')",
            'REPLACE, an explicit NULL in one row and DEFAULT in the next' => "REPLACE INTO people (id, name, score, born) VALUES (1, NULL, 5, '2020-01-01'), (2, DEFAULT, 6, '2020-01-02')",
            'REPLACE, an explicit NULL in a later row' => "REPLACE INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01'), (2, NULL, 6, '2020-01-02')",
            'REPLACE ... SELECT of an explicit NULL' => "REPLACE INTO people (id, name, score, born) SELECT 1, NULL, 5, '2020-01-01'",
        ];
        $existing = ["INSERT INTO people (id, name, score, born, note) VALUES (1, 'old', 9, '2019-01-01', 'kept')"];
        $overExisting = [
            'REPLACE over a row, a column left out' => "REPLACE INTO people (id, score, born) VALUES (1, 5, '2020-01-01')",
            'REPLACE over a row, an explicit NULL' => "REPLACE INTO people (id, name, score, born) VALUES (1, NULL, 5, '2020-01-01')",
            'REPLACE over a row, DEFAULT in place of the column' => "REPLACE INTO people SET id = 1, name = DEFAULT, score = 5, born = '2020-01-01'",
            'REPLACE over a row and a new row, a column left out' => "REPLACE INTO people (id, score, born) VALUES (2, 6, '2020-01-02'), (1, 5, '2020-01-01')",
            'REPLACE over a row, every column given' => "REPLACE INTO people (id, name, score, born) VALUES (1, 'a', 5, '2020-01-01')",
            'ON DUPLICATE KEY UPDATE over a row, a column left out' => "INSERT INTO people (id, score, born) VALUES (1, 5, '2020-01-01') ON DUPLICATE KEY UPDATE score = 7",
            'ON DUPLICATE KEY UPDATE over a row, the incoming value of a NULL in a later row' => "INSERT INTO people (id, name, score, born) VALUES (2, 'b', 6, '2020-01-02'), (1, NULL, 5, '2020-01-01') ON DUPLICATE KEY UPDATE name = VALUES(name)",
        ];
        foreach ($modes as $mode => $sqlMode) {
            foreach ([...$inserts, ...$replaces] as $case => $sql) {
                yield "$case, $mode" => [[], $sql, $sqlMode];
            }
            foreach ($overExisting as $case => $sql) {
                yield "$case, $mode" => [$existing, $sql, $sqlMode];
            }
        }
        yield 'REPLACE, DEFAULT in one row and NULL in the next, strict' => [[], "REPLACE INTO people (id, name, score, born) VALUES (1, DEFAULT, 5, '2020-01-01'), (2, NULL, 6, '2020-01-02')", 'STRICT_TRANS_TABLES'];
    }

    /**
     * @param list<string> $before Statements that write the rows the table holds before the statement compared
     */
    #[DataProvider('providerStatements')]
    public function testZtdLeavesOutAColumnAsMySqlDoes(array $before, string $sql, string $sqlMode): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = '$sqlMode'"];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $table = 'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL, score INT NOT NULL, born DATE NOT NULL, note VARCHAR(10))';
        $read = 'SELECT id, name, score, born, note FROM people ORDER BY id';
        try {
            $admin->exec($table);
            $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
            array_map($native->exec(...), $before);
            $expected = [Failure::of($native, $sql), Rows::of($native, $read, PDO::FETCH_NUM)];
            $admin->exec('DROP TABLE people');
            $admin->exec($table);
            $ztd = new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
            array_map($ztd->exec(...), $before);
            $actual = [Failure::of($ztd, $sql), Rows::of($ztd, $read, PDO::FETCH_NUM)];
        } finally {
            $admin->exec('DROP TABLE IF EXISTS people');
        }

        self::assertSame($expected, $actual);
    }
}
