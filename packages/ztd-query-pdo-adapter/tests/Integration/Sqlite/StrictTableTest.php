<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;
use Tests\Fake\StrictWrites;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

#[CoversNothing]
#[Medium]
final class StrictTableTest extends TestCase
{
    public function testStrictTableSupportsPreparedAndLiteralDml(): void
    {
        $rawPdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $rawPdo->exec('CREATE TABLE measurements (id INTEGER PRIMARY KEY, sensor TEXT NOT NULL, reading REAL NOT NULL, count INTEGER NOT NULL) STRICT');
        $ztdPdo = ZtdPdo::fromPdo($rawPdo);

        $insert = $ztdPdo->prepare('INSERT INTO measurements VALUES (?, ?, ?, ?)');
        self::assertNotFalse($insert);
        self::assertTrue($insert->execute([1, 'temp', 23.5, 100]));
        self::assertTrue($insert->execute([2, 'humidity', 60.0, 50]));

        self::assertSame(1, $ztdPdo->exec('UPDATE measurements SET count = count + 1 WHERE id = 1'));
        $delete = $ztdPdo->prepare('DELETE FROM measurements WHERE reading > ?');
        self::assertNotFalse($delete);
        self::assertTrue($delete->execute([50]));

        $statement = $ztdPdo->query('SELECT * FROM measurements ORDER BY id');
        self::assertNotFalse($statement);
        self::assertSame([
            ['id' => 1, 'sensor' => 'temp', 'reading' => 23.5, 'count' => 101],
        ], $statement->fetchAll());
    }

    /**
     * @return array<string, array{string, string|int|float, string, string}>
     */
    public static function providerRefusedValues(): array
    {
        return StrictWrites::crossed([
            // The cases of issue #751.
            "INTEGER given text 'xyz'" => ['INTEGER', 'xyz'],
            "INTEGER given text '42.75'" => ['INTEGER', '42.75'],
            'INTEGER given real 42.75' => ['INTEGER', 42.75],
            "REAL given text 'abc'" => ['REAL', 'abc'],
            "TEXT given text 'x' bound as bytes" => ['TEXT', 'x', ['bindValue as PARAM_LOB']],
        ]);
    }

    #[DataProvider('providerRefusedValues')]
    public function testValueSqliteRefusesIsRefused(string $type, string|int|float $value, string $statement, string $api): void
    {
        $write = StrictWrites::write($statement, $api, $value);
        $native = StrictWrites::outcome(StrictWrites::seeded($type, ' NOT NULL', false), $write);

        self::assertIsArray($native['thrown']);
        self::assertSame('23000', $native['thrown']['code']);
        self::assertSame($native, StrictWrites::outcome(StrictWrites::seeded($type, ' NOT NULL', true), $write));
    }

    /**
     * @return array<string, array{string, string|int|float, string, string}>
     */
    public static function providerAcceptedValues(): array
    {
        return StrictWrites::crossed([
            "INTEGER given text '42'" => ['INTEGER', '42'],
            "INTEGER given text '42.0'" => ['INTEGER', '42.0'],
            "INTEGER given text ' 42'" => ['INTEGER', ' 42'],
            "INTEGER given text '000123'" => ['INTEGER', '000123'],
            "INTEGER given text '3.0e+5'" => ['INTEGER', '3.0e+5'],
            'INTEGER given real 42.0' => ['INTEGER', 42.0],
            'REAL given integer 7' => ['REAL', 7],
            "REAL given text '1.5'" => ['REAL', '1.5'],
            'TEXT given integer 42' => ['TEXT', 42],
            "ANY given text '000123'" => ['ANY', '000123'],
            // Not through execute(): ZTD binds a PHP float passed to execute() as a REAL, where PDO binds it as text.
            'ANY given real 42.75' => ['ANY', 42.75, ['literal', 'bindValue']],
        ]);
    }

    #[DataProvider('providerAcceptedValues')]
    public function testValueSqliteConvertsIsStoredAsSqliteStoresIt(string $type, string|int|float $value, string $statement, string $api): void
    {
        $write = StrictWrites::write($statement, $api, $value);
        $native = StrictWrites::outcome(StrictWrites::seeded($type, ' NOT NULL', false), $write);

        self::assertNull($native['thrown']);
        self::assertSame($native, StrictWrites::outcome(StrictWrites::seeded($type, ' NOT NULL', true), $write));
    }

    /**
     * @return array<string, array{string, string|int|float|bool|null, int}>
     */
    public static function providerBindings(): array
    {
        $bindings = [
            'integer as PARAM_INT' => [42, PDO::PARAM_INT],
            "text '42' as PARAM_INT" => ['42', PDO::PARAM_INT],
            'true as PARAM_BOOL' => [true, PDO::PARAM_BOOL],
            'null as PARAM_NULL' => [null, PDO::PARAM_NULL],
            "text 'xyz' as PARAM_STR" => ['xyz', PDO::PARAM_STR],
            'real 42.0 as PARAM_STR' => [42.0, PDO::PARAM_STR],
            "text 'xyz' as PARAM_LOB" => ['xyz', PDO::PARAM_LOB],
        ];
        $cases = [];
        foreach (['INT', 'INTEGER', 'REAL', 'TEXT', 'BLOB', 'ANY'] as $type) {
            foreach ($bindings as $name => [$value, $kind]) {
                $cases[sprintf('%s given %s', $type, $name)] = [$type, $value, $kind];
            }
        }
        $unreadable = [
            // A stored BLOB whose bytes are text reads back as text through PDO (docs/spec.md of ztd-query-sqlite, Bytes).
            "BLOB given text 'xyz' as PARAM_LOB",
            "ANY given text 'xyz' as PARAM_LOB",
        ];

        return array_diff_key($cases, array_flip($unreadable));
    }

    #[DataProvider('providerBindings')]
    public function testBoundParameterIsStoredOrRefusedAsSqliteDoes(string $type, string|int|float|bool|null $value, int $kind): void
    {
        $write = static function (PDO $pdo) use ($value, $kind): int|false {
            $statement = $pdo->prepare('UPDATE readings SET value = ? WHERE id = 1');
            $statement->bindValue(1, $value, $kind);

            return $statement->execute() ? $statement->rowCount() : false;
        };

        self::assertSame(
            StrictWrites::outcome(StrictWrites::seeded($type, '', false), $write),
            StrictWrites::outcome(StrictWrites::seeded($type, '', true), $write),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function providerStatements(): array
    {
        $statements = [
            'REPLACE' => 'REPLACE INTO readings VALUES (1, %s)',
            'upsert' => 'INSERT INTO readings VALUES (1, 0) ON CONFLICT (id) DO UPDATE SET value = %s',
            'upsert from excluded' => 'INSERT INTO readings VALUES (1, %s) ON CONFLICT (id) DO UPDATE SET value = excluded.value',
            'INSERT ... SELECT' => 'INSERT INTO readings (id, value) SELECT 2, %s',
            'INSERT OR IGNORE' => 'INSERT OR IGNORE INTO readings VALUES (2, %s)',
            'UPDATE OR IGNORE' => 'UPDATE OR IGNORE readings SET value = %s',
            'value on the second row of an INSERT' => 'INSERT INTO readings VALUES (2, 8), (3, %s)',
            'value on the second row of an INSERT ... SELECT' => 'INSERT INTO readings SELECT 2, 8 UNION ALL SELECT 3, %s',
            'value on the second row of an UPDATE' => 'UPDATE readings SET value = CASE id WHEN 0 THEN 9 ELSE %s END',
            'value on the second row of an upsert' => 'INSERT INTO readings VALUES (0, 0), (1, 0) ON CONFLICT (id) DO UPDATE SET value = CASE excluded.id WHEN 0 THEN 9 ELSE %s END',
        ];
        $cases = [];
        foreach ($statements as $name => $sql) {
            foreach (["'xyz'", "'42'", '42.5', 'NULL'] as $value) {
                foreach (['NOT NULL' => ' NOT NULL', 'nullable' => ''] as $nullability => $notNull) {
                    $cases[sprintf('%s given %s, %s', $name, $value, $nullability)] = [
                        sprintf('CREATE TABLE readings (id INTEGER PRIMARY KEY, value INTEGER%s) STRICT', $notNull),
                        sprintf($sql, $value),
                    ];
                }
            }
        }
        $notStrictTyping = [
            // REPLACE resolves a NOT NULL conflict by the column's default, which is no part of STRICT typing.
            'REPLACE given NULL, NOT NULL',
        ];
        $cases = array_diff_key($cases, array_flip($notStrictTyping));
        $any = 'CREATE TABLE readings (id INTEGER PRIMARY KEY, value ANY NOT NULL) STRICT';
        $cases['ANY keeps text, a real and an integer'] = [$any, "INSERT INTO readings VALUES (2, '000123'), (3, 42.75), (4, '42')"];
        $cases['NULL into NOT NULL ANY on the second row'] = [$any, "INSERT INTO readings VALUES (2, 'x'), (3, NULL)"];
        $generated = "CREATE TABLE readings (id INTEGER PRIMARY KEY, value INTEGER, label TEXT, g INT AS (label || '0')) STRICT";
        $cases['generated value refused on the second row'] = [$generated, "INSERT INTO readings (id, label) VALUES (2, '2'), (3, 'x')"];
        $cases['generated value stored'] = [$generated, "INSERT INTO readings (id, label) VALUES (2, '2'), (3, '3')"];

        return $cases;
    }

    #[DataProvider('providerStatements')]
    public function testStatementWritesAsSqliteWrites(string $schema, string $sql): void
    {
        $write = static fn (PDO $pdo): int|false => $pdo->exec($sql);
        $native = StrictWrites::connection($schema, false);
        $native->exec('INSERT INTO readings (id, value) VALUES (0, 7), (1, 7)');
        $ztd = StrictWrites::connection($schema, true);
        $ztd->exec('INSERT INTO readings (id, value) VALUES (0, 7), (1, 7)');

        self::assertSame(StrictWrites::outcome($native, $write), StrictWrites::outcome($ztd, $write));
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function providerErrorModes(): array
    {
        $cases = [];
        foreach (['exception' => PDO::ERRMODE_EXCEPTION, 'silent' => PDO::ERRMODE_SILENT, 'warning' => PDO::ERRMODE_WARNING] as $modeName => $mode) {
            foreach (['exec', 'prepare'] as $api) {
                $cases[sprintf('%s, %s', $modeName, $api)] = [$mode, $api];
            }
        }

        return $cases;
    }

    #[DataProvider('providerErrorModes')]
    public function testRefusalOnALaterRowLeavesTheTableAsItWas(int $mode, string $api): void
    {
        $write = static function (PDO $pdo) use ($mode, $api): int|bool {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, $mode);
            set_error_handler(static fn (): bool => true);
            try {
                if ($api === 'exec') {
                    return $pdo->exec("INSERT INTO readings VALUES (2, 8), (3, 'xyz')");
                }

                return $pdo->prepare('INSERT INTO readings VALUES (2, 8), (3, ?)')->execute(['xyz']);
            } finally {
                restore_error_handler();
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            }
        };
        $native = StrictWrites::outcome(StrictWrites::seeded('INTEGER', ' NOT NULL', false), $write);

        self::assertSame([[1, 7, 'integer']], $native['rows']);
        self::assertSame($native, StrictWrites::outcome(StrictWrites::seeded('INTEGER', ' NOT NULL', true), $write));
    }
}
