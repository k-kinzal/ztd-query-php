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
     * @return iterable<string, array{int, string, list<string>}>
     */
    public static function providerStatements(): iterable
    {
        $reported = ['exception', 'code', 'sqlstate', 'message', 'returned', 'warnings', 'origins', 'errno', 'error'];
        $statements = [
            'duplicate primary key' => ["INSERT INTO users VALUES (1, 'b')", $reported],
            'NOT NULL column set to NULL' => ['UPDATE users SET name = NULL WHERE id = 1', $reported],
            'missing parent row' => ['INSERT INTO orders VALUES (1, 99)', $reported],
            'syntax error' => ['SELEC 1', $reported],
            'table that exists' => ['CREATE TABLE users (id INT PRIMARY KEY)', $reported],
            'DELETE target naming no table' => ['DELETE x FROM users', $reported],
            'DELETE target naming an aliased table by its name' => ['DELETE users FROM users AS u', $reported],
            'unknown column, which MySQL rejects' => ['SELECT nope FROM users', array_values(array_diff($reported, ['origins']))],
        ];
        $modes = ['strict' => MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, 'off' => MYSQLI_REPORT_OFF, 'error' => MYSQLI_REPORT_ERROR];
        foreach ($statements as $case => [$sql, $compared]) {
            foreach ($modes as $label => $mode) {
                yield "$case, $label" => [$mode, $sql, $compared];
            }
        }
    }

    /**
     * @param list<string> $compared
     */
    #[DataProvider('providerStatements')]
    public function testQueryFailsAStatementAsMysqliDoesInTheReportMode(int $mode, string $sql, array $compared): void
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

        self::assertSame(array_intersect_key(MysqliReporting::signalled($expected), array_flip($compared)), array_intersect_key($actual, array_flip($compared)));
        self::assertSame([['1', 'a']], $users);
    }

    /**
     * @param list<string> $compared
     */
    #[DataProvider('providerStatements')]
    public function testReal_queryFailsAStatementAsMysqliDoesInTheReportMode(int $mode, string $sql, array $compared): void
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

        self::assertSame(array_intersect_key(MysqliReporting::signalled($expected), array_flip($compared)), array_intersect_key($actual, array_flip($compared)));
        self::assertSame([['1', 'a']], $users);
    }

    /**
     * @return iterable<string, array{int, list<string>, string, list<int|string>}>
     */
    public static function providerPreparedStatements(): iterable
    {
        $statements = [
            'duplicate primary key' => ['INSERT INTO users VALUES (?, ?)', [1, 'b']],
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

        self::assertSame(array_intersect_key(MysqliReporting::signalled($expected), array_flip($compared)), array_intersect_key($actual, array_flip($compared)));
        self::assertSame([['1', 'a']], $users);
    }
}
