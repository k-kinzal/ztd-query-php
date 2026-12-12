<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Sql\Value\CastTypeResolver;
use ZtdQuery\Platform\MySql\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Platform\MySql\Sql\Value\YearColumn;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(ColumnStorage::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(CastTypeResolver::class)]
#[UsesClass(YearColumn::class)]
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
}
