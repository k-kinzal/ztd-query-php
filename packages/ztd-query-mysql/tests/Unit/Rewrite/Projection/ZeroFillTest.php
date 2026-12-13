<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Projection\ZeroFill;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;

#[CoversClass(ZeroFill::class)]
final class ZeroFillTest extends TestCase
{
    #[TestWith(['INT', '0'])]
    #[TestWith(['DECIMAL(5,2)', '0'])]
    #[TestWith(['VARCHAR(10)', "''"])]
    #[TestWith(['BLOB', "''"])]
    #[TestWith(["ENUM('b','a')", "'b'"])]
    #[TestWith(['DATE', "'0000-00-00'"])]
    #[TestWith(['TIME', "'00:00:00'"])]
    #[TestWith(['DATETIME', "'0000-00-00 00:00:00'"])]
    #[TestWith(['JSON', "'null'"])]
    public function testOfAnswersTheImplicitDefaultOfAType(string $type, string $expected): void
    {
        self::assertSame($expected, (new ZeroFill())->of((new MySqlColumnTypeMapper())->map($type)));
    }

    public function testOfAnswersNullForATypeItDoesNotKnow(): void
    {
        self::assertSame('NULL', (new ZeroFill())->of(null));
    }
}
