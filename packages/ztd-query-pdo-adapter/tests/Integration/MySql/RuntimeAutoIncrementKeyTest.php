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
use Tests\Fake\RuntimeKeyStatements;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
 */
#[CoversNothing]
#[Large]
final class RuntimeAutoIncrementKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string|array{string, list<mixed>}>, string, bool}>
     */
    public static function providerStatements(): iterable
    {
        $modes = ['default sql_mode' => '', 'NO_AUTO_VALUE_ON_ZERO' => 'NO_AUTO_VALUE_ON_ZERO'];
        $cases = RuntimeKeyStatements::all();
        foreach ($modes as $mode => $sqlMode) {
            foreach ($cases as $case => $statements) {
                foreach (['emulated prepares' => true, 'server prepares' => false] as $prepares => $emulated) {
                    yield "$case, $mode, $prepares" => [$statements, $sqlMode, $emulated];
                }
            }
        }
    }

    /**
     * @param list<string|array{string, list<mixed>}> $statements
     */
    #[DataProvider('providerStatements')]
    public function testZtdReportsAndAdvancesKeysAsMySqlDoes(array $statements, string $sqlMode, bool $emulated): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => $emulated,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), NULLIF('$sqlMode', ''))",
        ];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $table = 'CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(10))';
        try {
            $admin->exec('DROP TABLE IF EXISTS numbered');
            $admin->exec($table);
            $expected = KeyedInserts::reported(new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $statements);
            $admin->exec('DROP TABLE numbered');
            $admin->exec($table);
            $actual = KeyedInserts::reported(new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $statements);
        } finally {
            $admin->exec('DROP TABLE IF EXISTS numbered');
        }

        self::assertSame($expected, $actual);
    }
}
