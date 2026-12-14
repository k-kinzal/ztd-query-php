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
final class MultiDeleteTargetTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function providerStatements(): iterable
    {
        $statements = [
            'target naming no table' => 'DELETE x FROM other',
            'target with a wildcard naming no table' => 'DELETE x.* FROM other',
            'target of the USING form naming no table' => 'DELETE FROM x USING other',
            'target naming an aliased table by its name' => 'DELETE other FROM other AS o',
            'target naming an aliased table by its alias' => 'DELETE o FROM other AS o WHERE o.id = 1',
            'target naming a table by its name' => 'DELETE other FROM other WHERE id = 1',
            'target qualified by the current database' => 'DELETE {db}.other FROM other WHERE id = 1',
            'target naming a table qualified by the current database' => 'DELETE other FROM {db}.other WHERE id = 1',
            'target qualified by the current database naming an aliased table' => 'DELETE {db}.other FROM other AS o',
            'target qualified by the current database naming an alias' => 'DELETE {db}.o FROM other AS o',
            'target qualified by another database' => 'DELETE ztd_no_such_database.other FROM other',
            'target in another letter case' => 'DELETE OTHER FROM other',
            'alias in another letter case' => 'DELETE O FROM other AS o',
            'second target naming no table' => 'DELETE other, x FROM other',
            'target naming a table of a subquery' => 'DELETE t2 FROM other WHERE id IN (SELECT id FROM t2)',
            'target naming a CTE the FROM clause does not read' => 'WITH c AS (SELECT 1 AS id) DELETE c FROM other',
            'target naming a recursive CTE the FROM clause does not read' => 'WITH RECURSIVE r AS (SELECT id FROM r) DELETE r FROM other',
            'target naming no table, FROM reading a recursive CTE without UNION' => 'WITH RECURSIVE r AS (SELECT id FROM r) DELETE x FROM r',
            'target qualified by the current database naming a CTE' => 'WITH c AS (SELECT 1 AS id) DELETE {db}.c FROM c',
            'target naming the alias a CTE shares' => 'WITH c AS (SELECT 1 AS id) DELETE c FROM other AS c WHERE c.id = 2',
            'target naming no table, FROM naming an unknown table' => 'DELETE x FROM missing',
            'target naming no table, WHERE naming an unknown column' => 'DELETE x FROM other WHERE nope = 1',
            'target naming no table, FROM reading JSON_TABLE' => "DELETE _sqlfaker_identifier FROM JSON_TABLE ( ( ( ( ( USER ( ) ) ) ) ) , 'text' COLUMNS ( _sqlfaker_identifier FOR ORDINALITY ) ) AS `name`",
        ];
        foreach ($statements as $case => $sql) {
            yield $case => [$sql];
        }
    }

    #[DataProvider('providerStatements')]
    public function testZtdMatchesDeleteTargetsAsMySqlDoes(string $sql): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $sql = str_replace('{db}', $endpoint->database, $sql);
        $tables = ['CREATE TABLE other (id INT)', 'CREATE TABLE t2 (id INT)'];
        $rows = ['INSERT INTO other VALUES (1), (2)', 'INSERT INTO t2 VALUES (1)'];
        $read = ['SELECT id FROM other ORDER BY id', 'SELECT id FROM t2 ORDER BY id'];
        try {
            array_map($admin->exec(...), [...$tables, ...$rows]);
            $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
            $expected = [Failure::of($native, $sql), Rows::of($native, $read[0], PDO::FETCH_NUM), Rows::of($native, $read[1], PDO::FETCH_NUM)];
            $admin->exec('DROP TABLE other, t2');
            array_map($admin->exec(...), $tables);
            $ztd = new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
            array_map($ztd->exec(...), $rows);
            $actual = [Failure::of($ztd, $sql), Rows::of($ztd, $read[0], PDO::FETCH_NUM), Rows::of($ztd, $read[1], PDO::FETCH_NUM)];
        } finally {
            $admin->exec('DROP TABLE IF EXISTS other, t2');
        }

        self::assertSame($expected, $actual);
    }
}
