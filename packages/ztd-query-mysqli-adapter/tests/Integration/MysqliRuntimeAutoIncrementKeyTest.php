<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\InsertIdTables;
use Tests\Fake\MysqliServer;
use Tests\Fake\RuntimeKeyStatements;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;

#[CoversNothing]
#[Large]
final class MysqliRuntimeAutoIncrementKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string|array{string, list<mixed>}>}>
     */
    public static function providerStatements(): iterable
    {
        $cases = RuntimeKeyStatements::all();
        $constructions = [
            'constructor, default sql_mode' => ['constructor', ''],
            'fromMysqli, default sql_mode' => ['fromMysqli', ''],
            'fromMysqli, NO_AUTO_VALUE_ON_ZERO' => ['fromMysqli', 'NO_AUTO_VALUE_ON_ZERO'],
        ];
        foreach ($constructions as $construction => [$made, $sqlMode]) {
            foreach ($cases as $case => $statements) {
                yield "$case, $construction" => [$made, $sqlMode, $statements];
            }
        }
    }

    /**
     * @param list<string|array{string, list<mixed>}> $statements
     */
    #[DataProvider('providerStatements')]
    public function testZtdReportsAndAdvancesKeysAsMySqlDoes(string $construction, string $sqlMode, array $statements): void
    {
        $raw = MysqliServer::connect();
        try {
            InsertIdTables::create($raw);
            $native = MysqliServer::connectWithModes($sqlMode);
            $expected = InsertIdTables::trace($native, $statements);
            $native->close();
            InsertIdTables::drop($raw);
            InsertIdTables::create($raw);
            $ztd = $construction === 'fromMysqli' ? ZtdMysqli::fromMysqli(MysqliServer::connectWithModes($sqlMode)) : new ZtdMysqli(...MysqliServer::credentials());
            $actual = InsertIdTables::trace($ztd, $statements);
            $accessor = $ztd->lastInsertId();
            $ztd->close();
        } finally {
            InsertIdTables::drop($raw);
            $raw->close();
        }

        self::assertSame($expected, $actual);
        self::assertSame(InsertIdTables::lastAnswered($expected), (string) $accessor);
    }
}
