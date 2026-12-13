<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Schema\MySqlResultField;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;

#[CoversClass(MySqlResultField::class)]
#[UsesClass(MySqlSchemaParser::class)]
#[UsesClass(MySqlColumnTypeMapper::class)]
final class MySqlResultFieldTest extends TestCase
{
    #[TestWith(['id', 3, 11, 49667, 0, 63])]
    #[TestWith(['name', 253, 200, 4097, 0, null])]
    #[TestWith(['qty', 3, 11, 32769, 0, 63])]
    #[TestWith(['price', 246, 10, 0, 2, 63])]
    #[TestWith(['weight', 5, 22, 32768, 31, 63])]
    #[TestWith(['active', 1, 1, 32769, 0, 63])]
    #[TestWith(['tiny', 1, 4, 32768, 0, 63])]
    #[TestWith(['small', 2, 5, 32800, 0, 63])]
    #[TestWith(['medium', 9, 9, 32768, 0, 63])]
    #[TestWith(['big', 8, 20, 32801, 0, 63])]
    #[TestWith(['amount', 246, 5, 32, 0, 63])]
    #[TestWith(['ratio', 4, 12, 32768, 31, 63])]
    #[TestWith(['bits', 16, 8, 32, 0, 63])]
    #[TestWith(['born', 10, 10, 16512, 0, 63])]
    #[TestWith(['seen', 12, 23, 128, 3, 63])]
    #[TestWith(['stamp', 7, 19, 128, 0, 63])]
    #[TestWith(['changed', 7, 19, 1153, 0, 63])]
    #[TestWith(['span', 11, 10, 128, 0, 63])]
    #[TestWith(['yr', 13, 4, 32864, 0, 63])]
    #[TestWith(['code', 254, 40, 16392, 0, null])]
    #[TestWith(['latin', 253, 80, 0, 0, null])]
    #[TestWith(['raw', 254, 4, 128, 0, 63])]
    #[TestWith(['vraw', 253, 8, 128, 0, 63])]
    #[TestWith(['note', 252, 1020, 16, 0, null])]
    #[TestWith(['body', 252, 262140, 4113, 0, null])]
    #[TestWith(['story', 252, 67108860, 16, 0, null])]
    #[TestWith(['book', 252, 4294967295, 16, 0, null])]
    #[TestWith(['data', 252, 65535, 144, 0, 63])]
    #[TestWith(['mood', 254, 20, 256, 0, null])]
    #[TestWith(['tags', 254, 32, 2048, 0, null])]
    #[TestWith(['doc', 245, 4294967295, 144, 0, 63])]
    #[TestWith(['email', 253, 400, 20485, 0, null])]
    public function testOfAnswersTheMetadataMySqlSendsForAColumnOfTheTable(string $column, int $type, int $length, int $flags, int $decimals, ?int $charset): void
    {
        $table = (new MySqlSchemaParser())->parse(<<<'SQL'
            CREATE TABLE meta (
                id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50) NOT NULL, qty INT NOT NULL DEFAULT 0,
                price DECIMAL(8,2) NULL, weight DOUBLE NULL, active BOOLEAN NOT NULL DEFAULT TRUE, tiny TINYINT,
                small SMALLINT UNSIGNED, medium MEDIUMINT, big BIGINT UNSIGNED NOT NULL DEFAULT 0, amount DECIMAL(5) UNSIGNED,
                ratio FLOAT, bits BIT(8), born DATE, seen DATETIME(3), stamp TIMESTAMP NULL, changed TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, span TIME, yr YEAR, code CHAR(10),
                latin VARCHAR(20) CHARACTER SET latin1, raw BINARY(4), vraw VARBINARY(8), note TINYTEXT, body TEXT NOT NULL,
                story MEDIUMTEXT, book LONGTEXT, data BLOB, mood ENUM('happy', 'sad'), tags SET('a', 'bb', 'ccc'), doc JSON,
                email VARCHAR(100) NOT NULL, UNIQUE KEY (email), UNIQUE KEY (code, born)
            )
            SQL);
        self::assertNotNull($table);

        self::assertSame(['type' => $type, 'length' => $length, 'flags' => $flags, 'decimals' => $decimals, 'charsetnr' => $charset], (new MySqlResultField())->of($table, $column, 4));
    }

    #[TestWith(['GEOMETRY'])]
    #[TestWith(['TEXT(100)'])]
    #[TestWith(['NATIONAL CHAR(3)'])]
    public function testOfAnswersNullForATypeItDoesNotDescribe(string $type): void
    {
        $table = (new MySqlSchemaParser())->parse("CREATE TABLE t (c $type)");
        self::assertNotNull($table);

        self::assertNull((new MySqlResultField())->of($table, 'c', 4));
        self::assertNull((new MySqlResultField())->of($table, 'missing', 4));
    }

    public function testKeyFlagsMarksThePrimaryKeyAndTheFirstColumnOfEachUniqueKey(): void
    {
        $table = (new MySqlSchemaParser())->parse('CREATE TABLE t (a INT PRIMARY KEY, b INT UNIQUE, c INT, d INT, UNIQUE KEY (c, d))');
        self::assertNotNull($table);
        $field = new MySqlResultField();

        self::assertSame([16386, 16388, 16392, 16384], [$field->keyFlags($table, 'a'), $field->keyFlags($table, 'b'), $field->keyFlags($table, 'c'), $field->keyFlags($table, 'd')]);
    }

    #[TestWith(['INT UNSIGNED ZEROFILL', 3, 10, 96, 0])]
    #[TestWith(['FLOAT(7,3)', 4, 7, 0, 3])]
    #[TestWith(['FLOAT(30)', 5, 22, 0, 31])]
    #[TestWith(['DECIMAL', 246, 11, 0, 0])]
    #[TestWith(['DATETIME(6)', 12, 26, 128, 6])]
    #[TestWith(['TIME(2)', 11, 13, 128, 2])]
    #[TestWith(['tinyint(1)', 1, 1, 0, 0])]
    #[TestWith(['BIGINT', 8, 20, 0, 0])]
    public function testTypeAnswersTheProtocolTypeLengthFlagsAndDecimalsOfADeclaredType(string $declared, int $type, int $length, int $flags, int $decimals): void
    {
        $described = (new MySqlResultField())->type($declared, 4);

        self::assertNotNull($described);
        self::assertSame([$type, $length, $flags, $decimals, 63], [$described['type'], $described['length'], $described['flags'], $described['decimals'], $described['charsetnr']]);
    }

    /**
     * @param list<int> $expected
     */
    #[TestWith([10, 0, false, [246, 11, 0, 0, 63]])]
    #[TestWith([8, 2, true, [246, 9, 32, 2, 63]])]
    public function testDecimalAnswersTheMetadataOfADecimal(int $precision, int $scale, bool $unsigned, array $expected): void
    {
        self::assertSame($expected, (new MySqlResultField())->decimal($precision, $scale, $unsigned));
    }

    /**
     * @param list<int|null>|null $expected
     */
    #[TestWith(['INT', null, null, true, false, [3, 10, 32, 0, 63]])]
    #[TestWith(['SMALLINT', 3, null, false, true, [2, 3, 96, 0, 63]])]
    #[TestWith(['DECIMAL', 2, 2, false, false, [246, 4, 0, 2, 63]])]
    #[TestWith(['DOUBLE', 10, 4, false, false, [5, 10, 0, 4, 63]])]
    #[TestWith(['DATE', null, null, false, false, null])]
    public function testNumericAnswersTheMetadataOfANumericType(string $base, ?int $size, ?int $scale, bool $unsigned, bool $zerofill, ?array $expected): void
    {
        self::assertSame($expected, (new MySqlResultField())->numeric($base, $size, $scale, $unsigned, $zerofill));
    }

    /**
     * @param list<int|null>|null $expected
     */
    #[TestWith(['CHAR', null, 'CHAR', 3, [254, 3, 0, 0, null]])]
    #[TestWith(['VARCHAR', null, 'VARCHAR', 4, null])]
    #[TestWith(['TINYTEXT', null, 'TINYTEXT', 1, [252, 255, 16, 0, null]])]
    #[TestWith(['ENUM', null, "ENUM('a', 'éé')", 3, [254, 6, 256, 0, null]])]
    #[TestWith(['INT', null, 'INT', 4, null])]
    public function testCharacterAnswersTheMetadataOfAStringType(string $base, ?int $size, string $declared, int $bytes, ?array $expected): void
    {
        self::assertSame($expected, (new MySqlResultField())->character($base, $size, $declared, $bytes));
    }
}
