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
     * @return iterable<string, array{string, string}>
     */
    public static function providerStatements(): iterable
    {
        $modes = ['strict' => 'STRICT_TRANS_TABLES', 'not strict' => ''];
        $statements = [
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
        ];
        foreach ($modes as $mode => $sqlMode) {
            foreach ($statements as $case => $sql) {
                yield "$case, $mode" => [$sql, $sqlMode];
            }
        }
        yield 'REPLACE, not strict' => ["REPLACE INTO people (id, score, born) VALUES (1, 5, '2020-01-01')", ''];
    }

    #[DataProvider('providerStatements')]
    public function testZtdLeavesOutAColumnAsMySqlDoes(string $sql, string $sqlMode): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = '$sqlMode'"];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $table = 'CREATE TABLE people (id INT PRIMARY KEY, name VARCHAR(10) NOT NULL, score INT NOT NULL, born DATE NOT NULL, note VARCHAR(10))';
        $read = 'SELECT id, name, score, born, note FROM people ORDER BY id';
        try {
            $admin->exec($table);
            $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
            $expected = [Failure::of($native, $sql), Rows::of($native, $read, PDO::FETCH_NUM)];
            $admin->exec('DROP TABLE people');
            $admin->exec($table);
            $ztd = new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
            $actual = [Failure::of($ztd, $sql), Rows::of($ztd, $read, PDO::FETCH_NUM)];
        } finally {
            $admin->exec('DROP TABLE IF EXISTS people');
        }

        self::assertSame($expected, $actual);
    }
}
