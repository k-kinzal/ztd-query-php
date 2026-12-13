<?php

declare(strict_types=1);

namespace Tests\Integration;

use mysqli_result;
use mysqli_stmt;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\MysqliReporting;
use Tests\Fake\MysqliServer;
use Tests\Fake\RefusalTables;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliRefusalReportingTest extends TestCase
{
    /**
     * @return iterable<string, array{int, string}>
     */
    public static function providerStatements(): iterable
    {
        $statements = [
            'duplicate primary key' => "INSERT INTO users VALUES (1, 'b')",
            'NOT NULL column without a default' => 'INSERT INTO users (id) VALUES (2)',
            'NOT NULL column set to NULL' => 'UPDATE users SET name = NULL WHERE id = 1',
            'missing parent row' => 'INSERT INTO orders VALUES (1, 99)',
            'syntax error' => 'SELEC 1',
            'unknown column' => 'SELECT nope FROM users',
            'table that exists' => 'CREATE TABLE users (id INT PRIMARY KEY)',
        ];
        $modes = ['strict' => MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, 'off' => MYSQLI_REPORT_OFF, 'error' => MYSQLI_REPORT_ERROR];
        foreach ($statements as $case => $sql) {
            foreach ($modes as $label => $mode) {
                yield "$case, $label" => [$mode, $sql];
            }
        }
    }

    #[DataProvider('providerStatements')]
    public function testQueryFailsAStatementAsMysqliDoesInTheReportMode(int $mode, string $sql): void
    {
        $raw = MysqliServer::connect();
        try {
            RefusalTables::create($raw);
            $expected = MysqliReporting::of($mode, static fn (): mysqli_result|bool => $raw->query($sql), $raw);
            RefusalTables::clear($raw);
            $ztd = new ZtdMysqli(...MysqliServer::credentials());
            $ztd->query("INSERT INTO users VALUES (1, 'a')");
            $actual = MysqliReporting::of($mode, static fn (): mysqli_result|bool => $ztd->query($sql), $ztd);
            $users = RefusalTables::users($ztd);
            $ztd->close();
        } finally {
            RefusalTables::drop($raw);
            $raw->close();
        }

        self::assertSame($expected, $actual);
        self::assertSame([['1', 'a']], $users);
    }

    #[DataProvider('providerStatements')]
    public function testReal_queryFailsAStatementAsMysqliDoesInTheReportMode(int $mode, string $sql): void
    {
        $raw = MysqliServer::connect();
        try {
            RefusalTables::create($raw);
            $expected = MysqliReporting::of($mode, static fn (): bool => $raw->real_query($sql), $raw);
            RefusalTables::clear($raw);
            $ztd = new ZtdMysqli(...MysqliServer::credentials());
            $ztd->query("INSERT INTO users VALUES (1, 'a')");
            $actual = MysqliReporting::of($mode, static fn (): bool => $ztd->real_query($sql), $ztd);
            $users = RefusalTables::users($ztd);
            $ztd->close();
        } finally {
            RefusalTables::drop($raw);
            $raw->close();
        }

        self::assertSame($expected, $actual);
        self::assertSame([['1', 'a']], $users);
    }

    /**
     * @return iterable<string, array{int, list<string>, string, list<int|string>}>
     */
    public static function providerPreparedStatements(): iterable
    {
        $statements = [
            'duplicate primary key' => ['INSERT INTO users VALUES (?, ?)', [1, 'b']],
            'NOT NULL column without a default' => ['INSERT INTO users (id) VALUES (?)', [2]],
            'missing parent row' => ['INSERT INTO orders VALUES (?, ?)', [1, 99]],
        ];
        $modes = [
            'strict' => [MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, ['exception', 'code', 'sqlstate', 'message', 'warnings', 'origins']],
            'off' => [MYSQLI_REPORT_OFF, ['returned', 'warnings']],
            'error' => [MYSQLI_REPORT_ERROR, ['returned', 'warnings']],
        ];
        foreach ($statements as $case => [$sql, $params]) {
            foreach ($modes as $label => [$mode, $compared]) {
                yield "$case, $label" => [$mode, $compared, $sql, $params];
            }
        }
    }

    /**
     * @param list<string> $compared
     * @param list<int|string> $params
     */
    #[DataProvider('providerPreparedStatements')]
    public function testExecuteFailsAPreparedStatementAsMysqliDoesInTheReportMode(int $mode, array $compared, string $sql, array $params): void
    {
        $raw = MysqliServer::connect();
        try {
            RefusalTables::create($raw);
            $native = $raw->prepare($sql);
            self::assertInstanceOf(mysqli_stmt::class, $native);
            $expected = MysqliReporting::of($mode, static fn (): bool => $native->execute($params), $native);
            RefusalTables::clear($raw);
            $ztd = new ZtdMysqli(...MysqliServer::credentials());
            $ztd->query("INSERT INTO users VALUES (1, 'a')");
            $statement = $ztd->prepare($sql);
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $actual = MysqliReporting::of($mode, static fn (): bool => $statement->execute($params), $statement);
            $users = RefusalTables::users($ztd);
            $ztd->close();
        } finally {
            RefusalTables::drop($raw);
            $raw->close();
        }

        self::assertSame(array_intersect_key($expected, array_flip($compared)), array_intersect_key($actual, array_flip($compared)));
        self::assertSame([['1', 'a']], $users);
    }
}
