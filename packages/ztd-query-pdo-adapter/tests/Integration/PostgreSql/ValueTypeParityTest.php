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
final class ValueTypeParityTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, 'exec'|'execute'|'bind', string, list<mixed>}>
     */
    public static function providerWrites(): iterable
    {
        $writes = [
            '#609 INSERT of the integer 0 into a boolean' => ['exec', 'INSERT INTO acct (id, enabled) VALUES (2, 0)', []],
            '#609 UPDATE to the integer 0 of a boolean' => ['exec', 'UPDATE acct SET enabled = 0 WHERE id = 1', []],
            '#609 UPDATE of a boolean to an integer bound as one' => ['bind', 'UPDATE acct SET enabled = ? WHERE id = 1', [[0, PDO::PARAM_INT]]],
            '#609 INSERT of an integer bound as one into a boolean' => ['bind', 'INSERT INTO acct (id, enabled) VALUES (3, ?)', [[0, PDO::PARAM_INT]]],
            '#609 UPDATE of a boolean to an integer given to execute()' => ['execute', 'UPDATE acct SET enabled = ? WHERE id = 1', [0]],
            'UPDATE of a boolean to false given to execute()' => ['execute', 'UPDATE acct SET enabled = ? WHERE id = 1', [false]],
            'UPDATE of a boolean to false bound as a string' => ['bind', 'UPDATE acct SET enabled = ? WHERE id = 1', [[false, PDO::PARAM_STR]]],
            'UPDATE of a boolean to false bound as a boolean' => ['bind', 'UPDATE acct SET enabled = ? WHERE id = 1', [[false, PDO::PARAM_BOOL]]],
            'UPDATE of a boolean to a text column' => ['exec', 'UPDATE acct SET enabled = code', []],
            'UPDATE of a boolean to a comparison' => ['exec', 'UPDATE acct SET enabled = id = 2', []],
            '#610 UPDATE of a boolean to banana' => ['bind', 'UPDATE acct SET enabled = ? WHERE id = 1', [['banana', PDO::PARAM_STR]]],
            '#610 INSERT of banana into a boolean' => ['bind', 'INSERT INTO acct (id, enabled) VALUES (2, ?)', [['banana', PDO::PARAM_STR]]],
            '#610 UPDATE of no row to banana' => ['exec', "UPDATE acct SET enabled = 'banana' WHERE id = 99", []],
            '#724 INSERT of a value too long for VARCHAR(5)' => ['exec', "INSERT INTO acct (id, enabled, code) VALUES (2, TRUE, 'ABCDEF')", []],
            '#724 UPDATE to a value too long for VARCHAR(5)' => ['exec', "UPDATE acct SET code = 'ABCDEF' WHERE id = 1", []],
            '#724 UPDATE to a bound value too long for VARCHAR(5)' => ['bind', 'UPDATE acct SET code = ? WHERE id = 1', [['ABCDEF', PDO::PARAM_STR]]],
            '#724 UPDATE to a number too long for VARCHAR(5)' => ['exec', 'UPDATE acct SET code = 123456', []],
            'UPDATE of VARCHAR(5) cutting only spaces' => ['exec', "UPDATE acct SET code = 'ab     ' WHERE id = 1", []],
            'UPDATE to a value too long for CHAR(4)' => ['exec', "UPDATE acct SET initial = 'abcde'", []],
            'UPDATE of CHAR(4) to a shorter value' => ['exec', "UPDATE acct SET initial = 'xy'", []],
            'UPDATE to a bit string too short for BIT(4)' => ['exec', "UPDATE acct SET flags = B'101'", []],
            'UPDATE to a bit string too long for VARBIT(4)' => ['exec', "UPDATE acct SET mask = B'10110'", []],
            'INSERT ... SELECT of a value too long for VARCHAR(5)' => ['exec', "INSERT INTO acct (id, enabled, code) SELECT 2, 't', 'ABCDEF'", []],
            'upsert updating to a value too long for VARCHAR(5)' => ['exec', "INSERT INTO acct (id, enabled, code) VALUES (1, TRUE, 'x') ON CONFLICT (id) DO UPDATE SET code = 'ABCDEF'", []],
            'MERGE updating to a value too long for VARCHAR(5)' => ['exec', "MERGE INTO acct USING (SELECT 1 AS id) s ON acct.id = s.id WHEN MATCHED THEN UPDATE SET code = 'ABCDEF'", []],
            'MERGE inserting the integer 1 into a boolean' => ['exec', 'MERGE INTO acct USING (SELECT 2 AS id) s ON acct.id = s.id WHEN NOT MATCHED THEN INSERT (id, enabled) VALUES (s.id, 1)', []],
        ];
        foreach ([false => 'prepared', true => 'emulated'] as $emulate => $mode) {
            foreach ($writes as $name => [$method, $sql, $values]) {
                yield "$mode: $name" => [(bool) $emulate, $method, $sql, $values];
            }
        }
    }

    /**
     * @param 'exec'|'execute'|'bind' $method
     * @param list<mixed> $values
     */
    #[DataProvider('providerWrites')]
    public function testZtdConvertsWrittenValuesAsPostgreSqlAssignsThem(bool $emulate, string $method, string $sql, array $values): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $table = 'CREATE TABLE acct (id INTEGER PRIMARY KEY, enabled BOOLEAN NOT NULL, code VARCHAR(5), initial CHAR(4), flags BIT(4), mask VARBIT(4))';
        $rows = "INSERT INTO acct VALUES (1, TRUE, 'old', 'ab', B'1010', B'1')";
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => $emulate];

        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = PostgreSqlParity::written($native, $method, $sql, $values);
            $expectedRows = PostgreSqlParity::typed($native, 'SELECT * FROM acct ORDER BY id');

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = PostgreSqlParity::written($ztd, $method, $sql, $values);
            $actualRows = PostgreSqlParity::typed($ztd, 'SELECT * FROM acct ORDER BY id');
            $physical = PostgreSqlParity::rows($raw, 'SELECT * FROM acct');
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
        self::assertSame($expectedRows, $actualRows);
        self::assertSame([], $physical);
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function providerReads(): iterable
    {
        yield '#340 CHAR(n) keeps its padding' => [
            'CREATE TABLE t (id INTEGER PRIMARY KEY, c CHAR(10), d CHARACTER, v CHARACTER VARYING(4), n NAME)',
            "INSERT INTO t VALUES (1, 'kpoy', 'x', 'ab', 'abc'), (2, NULL, NULL, NULL, NULL)",
            ['SELECT * FROM t ORDER BY id', "SELECT id, octet_length(c) AS o, c || '|' AS concat, c = 'kpoy' AS same FROM t ORDER BY id"],
        ];
        yield 'time zones and precisions are kept' => [
            'CREATE TABLE t (id INTEGER PRIMARY KEY, tz TIMESTAMPTZ, ts TIMESTAMP(0), tm TIME(0), ttz TIMETZ, t3 TIMESTAMP(3) WITH TIME ZONE)',
            "INSERT INTO t VALUES (1, '2020-01-01 10:00:00+09', '2020-01-01 10:00:00.6', '10:00:00.6', '10:00:00+09', '2020-01-01 10:00:00.12345+02')",
            ['SELECT * FROM t ORDER BY id'],
        ];
        yield 'JSON keeps its text' => [
            'CREATE TABLE t (id INTEGER PRIMARY KEY, doc JSON, docb JSONB)',
            'INSERT INTO t VALUES (1, \'{"b": 1,  "a": [2]}\', \'{"b": 1,  "a": [2]}\')',
            ['SELECT * FROM t ORDER BY id'],
        ];
        yield '#348 CREATE TABLE AS keeps bit lengths, numeric scales and time precisions' => [
            'CREATE TABLE t (id INTEGER PRIMARY KEY, b BIT(8), vb BIT VARYING(8), n NUMERIC(6,2), ts TIMESTAMP(0), c CHAR(4))',
            "INSERT INTO t VALUES (1, B'00011000', B'01101100', 1.5, '2020-01-01 10:00:00', 'ab')",
            [
                'CREATE TABLE copy AS SELECT * FROM t',
                "INSERT INTO copy VALUES (2, B'11110000', B'1', 1.239, '2020-01-01 10:00:00.6', 'xy')",
                'SELECT * FROM copy ORDER BY id',
            ],
        ];
    }

    /**
     * @param list<string> $statements
     */
    #[DataProvider('providerReads')]
    public function testZtdReadsValuesWithTheTypesOfTheirColumns(string $table, string $rows, array $statements): void
    {
        $endpoint = \Testcontainers\Testcontainers::run(PostgreSqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false];

        $native = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $nativeSchema = PostgreSqlParity::schema($native);
        $raw = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $ztdSchema = PostgreSqlParity::schema($raw);

        try {
            $native->exec($table);
            $native->exec($rows);
            $expected = array_map(
                static fn (string $sql): array => str_starts_with($sql, 'SELECT') ? PostgreSqlParity::typed($native, $sql) : PostgreSqlParity::written($native, 'exec', $sql),
                $statements,
            );

            $raw->exec($table);
            $ztd = ZtdPdo::fromPdo($raw);
            $ztd->exec($rows);
            $actual = array_map(
                static fn (string $sql): array => str_starts_with($sql, 'SELECT') ? PostgreSqlParity::typed($ztd, $sql) : PostgreSqlParity::written($ztd, 'exec', $sql),
                $statements,
            );
        } finally {
            $native->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $nativeSchema));
            $raw->exec(sprintf('DROP SCHEMA IF EXISTS "%s" CASCADE', $ztdSchema));
        }

        self::assertSame($expected, $actual);
    }
}
