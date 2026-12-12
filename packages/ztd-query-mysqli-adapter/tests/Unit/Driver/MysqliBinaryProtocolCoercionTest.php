<?php

declare(strict_types=1);

namespace Tests\Unit\Driver;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion;

#[CoversClass(MysqliBinaryProtocolCoercion::class)]
#[Small]
final class MysqliBinaryProtocolCoercionTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int, int, int|float|string}>
     */
    public static function providerValues(): iterable
    {
        yield 'tinyint' => ['-1', MYSQLI_TYPE_TINY, 0, -1];
        yield 'smallint' => ['65535', MYSQLI_TYPE_SHORT, MYSQLI_UNSIGNED_FLAG, 65535];
        yield 'mediumint' => ['3', MYSQLI_TYPE_INT24, 0, 3];
        yield 'int' => ['4', MYSQLI_TYPE_LONG, 0, 4];
        yield 'zerofill int' => ['0000000004', MYSQLI_TYPE_LONG, MYSQLI_ZEROFILL_FLAG | MYSQLI_UNSIGNED_FLAG, '0000000004'];
        yield 'bigint' => ['-5', MYSQLI_TYPE_LONGLONG, 0, -5];
        yield 'unsigned bigint beyond int' => ['18446744073709551615', MYSQLI_TYPE_LONGLONG, MYSQLI_UNSIGNED_FLAG, '18446744073709551615'];
        yield 'bit' => ['5', MYSQLI_TYPE_BIT, MYSQLI_UNSIGNED_FLAG, 5];
        yield 'float' => ['0.1', MYSQLI_TYPE_FLOAT, 0, 0.1];
        yield 'double' => ['0.1', MYSQLI_TYPE_DOUBLE, 0, 0.1];
        yield 'decimal' => ['1.50', MYSQLI_TYPE_NEWDECIMAL, 0, '1.50'];
        yield 'year' => ['1999', MYSQLI_TYPE_YEAR, MYSQLI_UNSIGNED_FLAG, '1999'];
        yield 'year zero' => ['0000', MYSQLI_TYPE_YEAR, MYSQLI_UNSIGNED_FLAG | MYSQLI_ZEROFILL_FLAG, '0000'];
        yield 'varchar' => ['7', MYSQLI_TYPE_VAR_STRING, 0, '7'];
        yield 'date' => ['2020-01-01', MYSQLI_TYPE_DATE, 0, '2020-01-01'];
    }

    #[DataProvider('providerValues')]
    public function testValueTypesATextValueAsThePreparedProtocolDoes(string $value, int $type, int $flags, int|float|string $expected): void
    {
        self::assertSame($expected, (new MysqliBinaryProtocolCoercion())->value($value, $type, $flags));
    }

    public function testRowConvertsTheStringsOfDescribedColumnsOnly(): void
    {
        $row = ['id' => '7', 'ratio' => '0.5', 'name' => '9', 'missing' => null, 'typed' => 3, 'unknown' => '1'];
        $fields = [
            'id' => ['type' => MYSQLI_TYPE_LONG, 'flags' => 0],
            'ratio' => ['type' => MYSQLI_TYPE_DOUBLE, 'flags' => 0],
            'name' => ['type' => MYSQLI_TYPE_VAR_STRING, 'flags' => 0],
            'missing' => ['type' => MYSQLI_TYPE_LONG, 'flags' => 0],
            'typed' => ['type' => MYSQLI_TYPE_LONG, 'flags' => 0],
        ];
        self::assertSame(['id' => 7, 'ratio' => 0.5, 'name' => '9', 'missing' => null, 'typed' => 3, 'unknown' => '1'], (new MysqliBinaryProtocolCoercion())->row($row, $fields));
    }
}
