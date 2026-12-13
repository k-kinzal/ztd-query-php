<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Sql\Value\StorageDeclaration;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(StorageDeclaration::class)]
final class StorageDeclarationTest extends TestCase
{
    #[TestWith(['TINYINT'])]
    #[TestWith(['int(11) unsigned zerofill'])]
    #[TestWith(['BIGINT UNSIGNED'])]
    #[TestWith(['BOOLEAN'])]
    #[TestWith(['BIT(3)'])]
    #[TestWith(['YEAR(4)'])]
    #[TestWith(['DECIMAL(5,2) UNSIGNED'])]
    #[TestWith(['FLOAT(7,4)'])]
    #[TestWith(['DOUBLE PRECISION'])]
    #[TestWith(['DATE'])]
    #[TestWith(['DATETIME(6)'])]
    #[TestWith(['TIMESTAMP'])]
    #[TestWith(['TIME(3)'])]
    #[TestWith(['VARCHAR(3) CHARACTER SET latin1 COLLATE latin1_bin'])]
    #[TestWith(['CHAR(3) ASCII'])]
    #[TestWith(['NATIONAL VARCHAR(2)'])]
    #[TestWith(['NCHAR(2)'])]
    #[TestWith(['VARBINARY(4)'])]
    #[TestWith(['JSON'])]
    public function testOfStoresAValueInTheDeclaredType(string $declared): void
    {
        self::assertSame($declared, (new StorageDeclaration())->of(new ColumnDeclaration(ColumnTypeFamily::STRING, ' ' . $declared . ' ')));
    }

    #[TestWith(['TEXT'])]
    #[TestWith(['TINYTEXT'])]
    #[TestWith(['LONGBLOB'])]
    #[TestWith(["ENUM('a','b')"])]
    #[TestWith(["SET('a','b')"])]
    #[TestWith(['POINT'])]
    #[TestWith(['GEOMETRY'])]
    #[TestWith(['VECTOR(3)'])]
    #[TestWith(['LONG VARCHAR'])]
    #[TestWith(['NATIONAL TEXT'])]
    #[TestWith([''])]
    #[TestWith(['(3)'])]
    #[TestWith(["VARCHAR(3) COMMENT 'x'"])]
    #[TestWith(['INT -- x'])]
    #[TestWith(['INT /* x */'])]
    #[TestWith(['INT # x'])]
    #[TestWith(['INT; DROP TABLE t'])]
    public function testOfLeavesOutATypeNoFieldStoresAsTheColumnDoes(string $declared): void
    {
        self::assertNull((new StorageDeclaration())->of(new ColumnDeclaration(ColumnTypeFamily::STRING, $declared)));
    }
}
