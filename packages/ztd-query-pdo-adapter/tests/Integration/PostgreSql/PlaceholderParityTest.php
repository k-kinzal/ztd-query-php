<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql;

use Container\Endpoint;
use Container\PostgreSqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\PostgreSqlParity;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
 */
#[CoversNothing]
#[Large]
final class PlaceholderParityTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string, string, list<int>}>
     */
    public static function providerStatements(): iterable
    {
        $operators = ['?' => "'a'", '??' => "'a'", '?|' => "array['a']", '??|' => "array['a']", '?&' => "array['a', 'b']", '??&' => "array['a', 'b']"];
        foreach ([false => 'prepared', true => 'emulated'] as $emulate => $mode) {
            foreach ($operators as $operator => $operand) {
                yield "$mode query SELECT $operator" => [(bool) $emulate, 'query', "SELECT id FROM docs WHERE meta $operator $operand", []];
                yield "$mode prepare SELECT $operator" => [(bool) $emulate, 'prepare', "SELECT id FROM docs WHERE meta $operator $operand AND id > ?", [0]];
                yield "$mode query UPDATE $operator" => [(bool) $emulate, 'query', "UPDATE docs SET name = 'z' WHERE meta $operator $operand", []];
                yield "$mode exec UPDATE $operator" => [(bool) $emulate, 'exec', "UPDATE docs SET name = 'z' WHERE meta $operator $operand", []];
                yield "$mode prepare UPDATE $operator" => [(bool) $emulate, 'prepare', "UPDATE docs SET name = 'z' WHERE meta $operator $operand AND id > ?", [0]];
            }
        }
    }

    /**
     * @param list<int> $params
     */
    #[DataProvider('providerStatements')]
    public function testZtdReadsPlaceholdersWhenPdoDoes(bool $emulate, string $method, string $sql, array $params): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'CREATE TABLE docs (id INTEGER PRIMARY KEY, name TEXT, meta JSONB)';
        $rows = "INSERT INTO docs VALUES (1, 'x', '{\"a\": 1}'), (2, 'y', '{\"a\": 1, \"b\": 2}'), (3, 'w', '{\"c\": 3}')";
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => $emulate];

        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = PostgreSqlParity::outcomeBy($native, $method, $sql, $params);
            $expectedRows = PostgreSqlParity::rows($native, 'SELECT * FROM docs');

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = PostgreSqlParity::outcomeBy($ztd, $method, $sql, $params, $expected[0] === 'changed');
            $actualRows = PostgreSqlParity::rows($ztd, 'SELECT * FROM docs');
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
    }
}
