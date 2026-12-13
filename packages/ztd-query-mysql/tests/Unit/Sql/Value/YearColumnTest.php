<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Sql\Value\YearColumn;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(YearColumn::class)]
final class YearColumnTest extends TestCase
{
    #[TestWith([ColumnTypeFamily::INTEGER, 'YEAR', true])]
    #[TestWith([ColumnTypeFamily::INTEGER, 'year(4)', true])]
    #[TestWith([ColumnTypeFamily::INTEGER, ' Year ( 4 ) ', true])]
    #[TestWith([ColumnTypeFamily::UNKNOWN, 'YEAR', true])]
    #[TestWith([ColumnTypeFamily::INTEGER, 'INT', false])]
    #[TestWith([ColumnTypeFamily::INTEGER, 'YEAR(2)', false])]
    #[TestWith([ColumnTypeFamily::INTEGER, 'YEARS', false])]
    #[TestWith([ColumnTypeFamily::STRING, 'YEAR', false])]
    public function testMatches(ColumnTypeFamily $family, string $nativeType, bool $expected): void
    {
        self::assertSame($expected, (new YearColumn())->matches(new ColumnDeclaration($family, $nativeType)));
    }

    public function testMatchesNoType(): void
    {
        self::assertFalse((new YearColumn())->matches(null));
    }
}
