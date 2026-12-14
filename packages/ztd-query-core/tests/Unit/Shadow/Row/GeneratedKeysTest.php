<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Row;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Connection\ResultColumn;
use ZtdQuery\Connection\ResultSet;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Shadow\Row\GeneratedKeys;

#[CoversClass(GeneratedKeys::class)]
final class GeneratedKeysTest extends TestCase
{
    public function testReadTakesTheMarkerOffTheRowsAndReadsTheFirstGeneratedAndLargestKey(): void
    {
        $type = new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT');
        $resultSet = new ResultSet(
            [
                ['id' => 7, 'name' => 'a', '__ztd_generated' => 0],
                ['id' => '9', 'name' => 'b', '__ztd_generated' => '1'],
                ['id' => 8, 'name' => 'c', '__ztd_generated' => 1],
                ['id' => 3, 'name' => 'd', '__ztd_generated' => 0],
            ],
            [new ResultColumn('id', $type), new ResultColumn('name', $type), new ResultColumn('__ztd_generated', $type)],
        );

        [$written, $keys] = (new GeneratedKeys('users', 'id', 4))->read($resultSet);

        self::assertSame([['id' => 7, 'name' => 'a'], ['id' => '9', 'name' => 'b'], ['id' => 8, 'name' => 'c'], ['id' => 3, 'name' => 'd']], $written->rows);
        self::assertSame(['id', 'name'], array_map(static fn (ResultColumn $column): string => $column->name, $written->columns));
        self::assertSame(['users', 'id', 4, [[7, false], [9, true], [8, true], [3, false]]], [$keys->table, $keys->column, $keys->listed, $keys->keys]);
    }

    public function testReadFindsNoKeyWhereNoRowHasOne(): void
    {
        [$written, $keys] = (new GeneratedKeys('users', 'id'))->read(new ResultSet([['id' => null, '__ztd_generated' => 1], ['name' => 'a']], []));

        self::assertSame([['id' => null], ['name' => 'a']], $written->rows);
        self::assertSame([[], null, null], [$keys->keys, $keys->largest(), $keys->first()]);
    }

    public function testReadLeavesTheRowsOfAStatementWithoutAGeneratedKeyColumnAlone(): void
    {
        $resultSet = new ResultSet([['id' => 1, '__ztd_generated' => 1]], []);
        $none = new GeneratedKeys();

        self::assertSame([$resultSet, $none], $none->read($resultSet));
    }

    public function testFirstAnswersTheFirstKeyGenerated(): void
    {
        self::assertSame([8, null], [(new GeneratedKeys('users', 'id', 0, [[9, true], [3, false], [8, true]]))->first(), (new GeneratedKeys('users', 'id', 0, [[3, false]]))->first()]);
    }

    public function testLargestAnswersTheLargestKeyGeneratedOrGiven(): void
    {
        self::assertSame([9, null], [(new GeneratedKeys('users', 'id', 0, [[3, true], [9, false], [8, true]]))->largest(), (new GeneratedKeys())->largest()]);
    }

    #[TestWith([5, 5])]
    #[TestWith(['5', 5])]
    #[TestWith(['-5', -5])]
    #[TestWith(['5.0', null])]
    #[TestWith([5.0, null])]
    #[TestWith([null, null])]
    public function testIntegerAnswersTheWholeNumberAValueStandsFor(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, GeneratedKeys::integer($value));
    }
}
