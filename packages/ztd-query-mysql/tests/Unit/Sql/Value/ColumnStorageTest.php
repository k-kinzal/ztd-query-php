<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Platform\MySql\Sql\Value\StorageDeclaration;
use ZtdQuery\Platform\MySql\Sql\Value\YearColumn;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(ColumnStorage::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(CastTypeResolver::class)]
#[UsesClass(YearColumn::class)]
#[UsesClass(StorageDeclaration::class)]
final class ColumnStorageTest extends TestCase
{
    public function testRenderWritesAYearAsItsFourDigits(): void
    {
        self::assertSame(
            "LPAD(CAST(CAST(26 AS YEAR) AS CHAR), 4, '0')",
            (new ColumnStorage(new MySqlCastRenderer()))->render('26', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'YEAR')),
        );
    }

    public function testRenderCastsAValueOfAnotherType(): void
    {
        self::assertSame(
            'CAST(1.6 AS SIGNED)',
            (new ColumnStorage(new MySqlCastRenderer()))->render('1.6', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')),
        );
    }

    public function testReadReadsAYearAsTheNumberItsDigitsSpell(): void
    {
        self::assertSame(
            'CAST(CAST(`y` AS UNSIGNED) AS YEAR)',
            (new ColumnStorage(new MySqlCastRenderer()))->read('`y`', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'year(4)')),
        );
    }

    public function testReadLeavesAValueOfAnotherType(): void
    {
        self::assertSame(
            '`i`',
            (new ColumnStorage(new MySqlCastRenderer()))->read('`i`', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')),
        );
    }

    public function testAssignStoresTheValueInAFieldOfTheColumnsType(): void
    {
        self::assertSame(
            "CAST((WITH RECURSIVE `__ztd_store` (`__ztd_level`, `n`) AS (SELECT 0, `__ztd_type`.`__ztd_value` FROM JSON_TABLE('[0]', '$[*]' COLUMNS (`__ztd_value` TINYINT UNSIGNED PATH '$.none')) AS `__ztd_type`"
            . ' UNION ALL SELECT 1, `t`.`n` + 1 FROM `__ztd_store` WHERE `__ztd_level` = 0) SELECT `n` FROM `__ztd_store` WHERE `__ztd_level` = 1) AS SIGNED)',
            (new ColumnStorage(new MySqlCastRenderer()))->assign('`t`.`n` + 1', 'n', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'TINYINT UNSIGNED')),
        );
    }

    public function testAssignNamesTheFieldOtherwiseWhenTheValueReadsTheColumnsName(): void
    {
        self::assertSame(
            "CAST((WITH RECURSIVE `__ztd_store` (`__ztd_level`, `__ztd_value`) AS (SELECT 0, `__ztd_type`.`__ztd_value` FROM JSON_TABLE('[0]', '$[*]' COLUMNS (`__ztd_value` VARCHAR(3) PATH '$.none')) AS `__ztd_type`"
            . " UNION ALL SELECT 1, CONCAT(V, 'x') FROM `__ztd_store` WHERE `__ztd_level` = 0) SELECT `__ztd_value` FROM `__ztd_store` WHERE `__ztd_level` = 1) AS CHAR)",
            (new ColumnStorage(new MySqlCastRenderer()))->assign("CONCAT(V, 'x')", 'v', new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR(3)')),
        );
    }

    public function testAssignWritesAYearAsItsFourDigits(): void
    {
        self::assertSame(
            "LPAD(CAST((WITH RECURSIVE `__ztd_store` (`__ztd_level`, `y`) AS (SELECT 0, `__ztd_type`.`__ztd_value` FROM JSON_TABLE('[0]', '$[*]' COLUMNS (`__ztd_value` YEAR PATH '$.none')) AS `__ztd_type`"
            . " UNION ALL SELECT 1, 100 FROM `__ztd_store` WHERE `__ztd_level` = 0) SELECT `y` FROM `__ztd_store` WHERE `__ztd_level` = 1) AS CHAR), 4, '0')",
            (new ColumnStorage(new MySqlCastRenderer()))->assign('100', 'y', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'YEAR')),
        );
    }

    public function testAssignCastsAValueOfATypeNoFieldStoresAsTheColumnDoes(): void
    {
        self::assertSame(
            "CAST('abc' AS CHAR)",
            (new ColumnStorage(new MySqlCastRenderer()))->assign("'abc'", 't', new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TINYTEXT')),
        );
    }

    public function testAssignCastsNull(): void
    {
        self::assertSame(
            'CAST(null AS SIGNED)',
            (new ColumnStorage(new MySqlCastRenderer()))->assign('null', 'n', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT')),
        );
    }

    public function testReadsAnUnqualifiedNameOfTheColumnInAnyCaseOrQuote(): void
    {
        $storage = new ColumnStorage(new MySqlCastRenderer());

        self::assertTrue($storage->reads('N + 1', 'n'));
        self::assertTrue($storage->reads('`n` + 1', 'n'));
        self::assertTrue($storage->reads('COALESCE(`a``b`, 0)', 'a`b'));
    }

    public function testReadsNoLiteralParameterOrQualifiedName(): void
    {
        $storage = new ColumnStorage(new MySqlCastRenderer());

        self::assertFalse($storage->reads("'n'", 'n'));
        self::assertFalse($storage->reads('`t`.`n` + ?', 'n'));
        self::assertFalse($storage->reads('1', '1'));
        self::assertFalse($storage->reads('m + 1', 'n'));
    }

    public function testReadsWhatItCannotTokenize(): void
    {
        self::assertTrue((new ColumnStorage(new MySqlCastRenderer()))->reads("'unterminated", 'n'));
    }

    public function testUnquotedReadsANameWithoutItsQuotes(): void
    {
        $storage = new ColumnStorage(new MySqlCastRenderer());

        self::assertSame('a`b', $storage->unquoted('`a``b`'));
        self::assertSame('a"b', $storage->unquoted('"a""b"'));
        self::assertSame('ab', $storage->unquoted('ab'));
        self::assertSame('`', $storage->unquoted('`'));
    }
}
