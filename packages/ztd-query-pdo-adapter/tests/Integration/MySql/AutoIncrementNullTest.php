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
use Tests\Fake\KeyedInserts;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class AutoIncrementNullTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string|array{string, list<mixed>}>, string}>
     */
    public static function providerStatements(): iterable
    {
        $modes = ['default sql_mode' => '', 'NO_AUTO_VALUE_ON_ZERO' => 'NO_AUTO_VALUE_ON_ZERO'];
        $cases = [
            'NULL' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a')", "INSERT INTO numbered (id, name) VALUES (NULL, 'b')"],
            '0' => ["INSERT INTO numbered (id, name) VALUES (0, 'a')", "INSERT INTO numbered (id, name) VALUES (NULL, 'b')"],
            'DEFAULT' => ["INSERT INTO numbered (id, name) VALUES (DEFAULT, 'a'), (DEFAULT, 'b')"],
            'NULL without a column list' => ["INSERT INTO numbered VALUES (NULL, 'a'), (NULL, 'b')"],
            'NULL, an explicit key, NULL and 0 in one statement' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a'), (5, 'b'), (NULL, 'c'), (0, 'd')"],
            'an explicit key above the counter, then NULL' => ["INSERT INTO numbered (id, name) VALUES (10, 'a'), (NULL, 'b')"],
            'an explicit key above the counter, then DEFAULT' => ["INSERT INTO numbered (id, name) VALUES (10, 'a'), (DEFAULT, 'b')"],
            'an explicit key below the counter, then NULL' => ["INSERT INTO numbered (id, name) VALUES (5, 'a')", "INSERT INTO numbered (id, name) VALUES (2, 'b'), (NULL, 'c')"],
            'SET to NULL' => ["INSERT INTO numbered SET id = NULL, name = 'a'", "INSERT INTO numbered SET id = NULL, name = 'b'"],
            'REPLACE with NULL' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a')", "REPLACE INTO numbered (id, name) VALUES (NULL, 'b')"],
            'INSERT ... SELECT of NULL' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a')", "INSERT INTO numbered (id, name) SELECT NULL, CONCAT(name, '2') FROM numbered"],
            'INSERT ... SELECT of keys and NULL' => ["INSERT INTO numbered (id, name) SELECT 7, 'a' UNION ALL SELECT NULL, 'b'"],
            'a parameter bound to NULL' => [['INSERT INTO numbered (id, name) VALUES (?, ?)', [null, 'a']], ['INSERT INTO numbered (id, name) VALUES (?, ?)', [null, 'b']]],
            'a parameter bound to a key, then to NULL' => [['INSERT INTO numbered (id, name) VALUES (?, ?)', [7, 'a']], ['INSERT INTO numbered (id, name) VALUES (?, ?)', [null, 'b']]],
            'parameters bound to a key and NULL in one statement' => [['INSERT INTO numbered (id, name) VALUES (?, ?), (?, ?)', [7, 'a', null, 'b']]],
            'a NULL key after a deleted row' => ["INSERT INTO numbered (id, name) VALUES (NULL, 'a'), (NULL, 'b')", 'DELETE FROM numbered WHERE id = 2', "INSERT INTO numbered (id, name) VALUES (NULL, 'c')"],
        ];
        foreach ($modes as $mode => $sqlMode) {
            foreach ($cases as $case => $statements) {
                yield "$case, $mode" => [$statements, $sqlMode];
            }
        }
    }

    /**
     * @param list<string|array{string, list<mixed>}> $statements
     */
    #[DataProvider('providerStatements')]
    public function testZtdNumbersTheRowsAsMySqlNumbersThem(array $statements, string $sqlMode): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), NULLIF('$sqlMode', ''))"];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $table = 'CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10))';
        try {
            $admin->exec($table);
            $expected = KeyedInserts::outcome(new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $statements);
            $admin->exec('DROP TABLE numbered');
            $admin->exec($table);
            $actual = KeyedInserts::outcome(new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $statements);
        } finally {
            $admin->exec('DROP TABLE IF EXISTS numbered');
        }

        self::assertSame($expected, $actual);
    }
}
