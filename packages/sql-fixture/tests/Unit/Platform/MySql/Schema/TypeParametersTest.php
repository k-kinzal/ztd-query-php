<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\MySql\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\MySql\Schema\TypeParameters as Subject;
use SqlSemantics\Platform\MySql\Semantics;

#[CoversClass(Subject::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\SqlFixture\Schema\TypeShape::class)]
final class TypeParametersTest extends TestCase
{
    public function testSymbolsDropTheSuffixesThatDifferBetweenReleases(): void
    {
        $modern = (new Semantics('mysql-8.4.7'))->analyze('CREATE TABLE t (c TINYTEXT BYTE)')->tree()->find('type')[0];
        $legacy = (new Semantics('mysql-5.7.44'))->analyze('CREATE TABLE t (c TINYTEXT BYTE)')->tree()->find('type')[0];

        self::assertSame(['TINYTEXT', 'BYTE'], (new Subject())->symbols($modern));
        self::assertSame(['TINYTEXT', 'BYTE'], (new Subject())->symbols($legacy));
    }

    #[DataProvider('providerCharsets')]
    public function testHasBinaryCharsetRecognisesEverySpellingOfTheBinaryCharacterSet(string $type, bool $expected): void
    {
        $node = (new Semantics('mysql-8.4.7'))->analyze("CREATE TABLE t (c {$type})")->tree()->find('type')[0];

        self::assertSame($expected, (new Subject())->hasBinaryCharset($node));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providerCharsets(): iterable
    {
        yield 'BYTE' => ['CHAR(2) BYTE', true];
        yield 'CHARACTER SET binary' => ['CHAR(2) CHARACTER SET binary', true];
        yield 'quoted CHARSET' => ['VARCHAR(2) CHARSET "binary"', true];
        yield 'identifier' => ['TEXT CHARACTER SET `binary`', true];
        yield 'binary collation' => ['CHAR(2) BINARY', false];
        yield 'another character set' => ['CHAR(2) CHARACTER SET latin1', false];
    }

    public function testStoredNameResolvesSynonymsAndTheBinaryCharacterSet(): void
    {
        $types = (new Semantics('mysql-8.4.7'))->analyze('CREATE TABLE t (a NATIONAL CHAR VARYING(3), b LONG VARBINARY, c VARCHAR(2) BYTE, d FLOAT(30), e INT4)')->tree()->find('type');

        self::assertSame(
            ['VARCHAR', 'MEDIUMBLOB', 'VARBINARY', 'FLOAT', 'INT'],
            array_map(static fn ($type): string => (new Subject())->storedName($type), $types),
        );
    }

    public function testIsUnsignedFollowsUnsignedAndTheAttributesThatImplyIt(): void
    {
        $semantics = new Semantics('mysql-8.4.7');
        $types = $semantics->analyze('CREATE TABLE t (a INT UNSIGNED, b INT ZEROFILL, c SERIAL, d INT SIGNED, e INT)')->tree()->find('type');

        self::assertSame(
            [true, true, true, false, false],
            array_map(static fn ($type): bool => (new Subject())->isUnsigned($type), $types),
        );
    }

    /**
     * @param array{?int, ?int, ?int} $dimensions length, precision and scale
     */
    #[DataProvider('providerStoredTypesInEachRelease')]
    public function testParseReadsTheTypeTheServerStores(string $release, string $declared, string $stored, array $dimensions): void
    {
        $node = (new Semantics($release))->analyze("CREATE TABLE t (c {$declared})")->tree()->find('type')[0];
        $shape = (new Subject())->parse($node);

        self::assertSame($stored, $shape->type);
        self::assertSame($dimensions, [$shape->length, $shape->precision, $shape->scale]);
    }

    /**
     * @return iterable<string, array{string, string, string, array{?int, ?int, ?int}}>
     */
    public static function providerStoredTypesInEachRelease(): iterable
    {
        foreach (['mysql-5.6.51', 'mysql-5.7.44', 'mysql-8.0.44', 'mysql-9.1.0'] as $release) {
            foreach (self::providerTypesMySql91ReportsInShowCreateTable() as $name => [$declared, $stored, $dimensions]) {
                yield "{$release} {$name}" => [$release, $declared, $stored, $dimensions];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, array{?int, ?int, ?int}}>
     */
    public static function providerTypesMySql91ReportsInShowCreateTable(): iterable
    {
        yield 'INTEGER' => ['INTEGER', 'INT', [null, null, null]];
        yield 'INT1' => ['INT1', 'TINYINT', [null, null, null]];
        yield 'MIDDLEINT' => ['MIDDLEINT', 'MEDIUMINT', [null, null, null]];
        yield 'INT8' => ['INT8', 'BIGINT', [null, null, null]];
        yield 'BOOL' => ['BOOL', 'TINYINT', [1, null, null]];
        yield 'BOOLEAN' => ['BOOLEAN', 'TINYINT', [1, null, null]];
        yield 'SERIAL' => ['SERIAL', 'BIGINT', [null, null, null]];
        yield 'REAL' => ['REAL', 'DOUBLE', [null, null, null]];
        yield 'DOUBLE PRECISION' => ['DOUBLE PRECISION', 'DOUBLE', [null, null, null]];
        yield 'FLOAT4' => ['FLOAT4', 'FLOAT', [null, null, null]];
        yield 'FLOAT8' => ['FLOAT8', 'DOUBLE', [null, null, null]];
        yield 'FLOAT(10)' => ['FLOAT(10)', 'FLOAT', [null, null, null]];
        yield 'FLOAT(30)' => ['FLOAT(30)', 'DOUBLE', [null, null, null]];
        yield 'DEC' => ['DEC', 'DECIMAL', [null, 10, 0]];
        yield 'NUMERIC(5)' => ['NUMERIC(5)', 'DECIMAL', [null, 5, 0]];
        yield 'FIXED(4,1)' => ['FIXED(4,1)', 'DECIMAL', [null, 4, 1]];
        yield 'BIT(3)' => ['BIT(3)', 'BIT', [3, null, null]];
        yield 'CHARACTER(2)' => ['CHARACTER(2)', 'CHAR', [2, null, null]];
        yield 'NCHAR(1)' => ['NCHAR(1)', 'CHAR', [1, null, null]];
        yield 'CHAR VARYING(2)' => ['CHAR VARYING(2)', 'VARCHAR', [2, null, null]];
        yield 'VARCHARACTER(3)' => ['VARCHARACTER(3)', 'VARCHAR', [3, null, null]];
        yield 'NATIONAL CHAR VARYING(3)' => ['NATIONAL CHAR VARYING(3)', 'VARCHAR', [3, null, null]];
        yield 'NCHAR VARCHAR(2)' => ['NCHAR VARCHAR(2)', 'VARCHAR', [2, null, null]];
        yield 'NVARCHAR(2)' => ['NVARCHAR(2)', 'VARCHAR', [2, null, null]];
        yield 'CHAR(3) BINARY' => ['CHAR(3) BINARY', 'CHAR', [3, null, null]];
        yield 'CHAR BYTE' => ['CHAR BYTE', 'BINARY', [null, null, null]];
        yield 'CHAR(2) CHARACTER SET binary' => ['CHAR(2) CHARACTER SET binary', 'BINARY', [2, null, null]];
        yield 'VARCHAR(4) BYTE' => ['VARCHAR(4) BYTE', 'VARBINARY', [4, null, null]];
        yield 'TINYTEXT BYTE' => ['TINYTEXT BYTE', 'TINYBLOB', [null, null, null]];
        yield 'TEXT BYTE' => ['TEXT BYTE', 'BLOB', [null, null, null]];
        yield 'MEDIUMTEXT BYTE' => ['MEDIUMTEXT BYTE', 'MEDIUMBLOB', [null, null, null]];
        yield 'LONGTEXT CHARACTER SET binary' => ['LONGTEXT CHARACTER SET binary', 'LONGBLOB', [null, null, null]];
        yield 'LONG' => ['LONG', 'MEDIUMTEXT', [null, null, null]];
        yield 'LONG VARCHAR' => ['LONG VARCHAR', 'MEDIUMTEXT', [null, null, null]];
        yield 'LONG VARCHAR BINARY' => ['LONG VARCHAR BINARY', 'MEDIUMTEXT', [null, null, null]];
        yield 'LONG BYTE' => ['LONG BYTE', 'MEDIUMBLOB', [null, null, null]];
        yield 'LONG CHARACTER SET binary' => ['LONG CHARACTER SET binary', 'MEDIUMBLOB', [null, null, null]];
        yield 'LONG VARBINARY' => ['LONG VARBINARY', 'MEDIUMBLOB', [null, null, null]];
        yield 'ENUM' => ["ENUM('a') BYTE", 'ENUM', [null, null, null]];
        yield 'POINT' => ['POINT', 'POINT', [null, null, null]];
        yield 'YEAR' => ['YEAR', 'YEAR', [null, null, null]];
    }
}
