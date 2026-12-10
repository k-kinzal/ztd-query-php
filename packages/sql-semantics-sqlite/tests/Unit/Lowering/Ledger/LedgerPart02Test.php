<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\LedgerPart02;

#[CoversClass(LedgerPart02::class)]
final class LedgerPart02Test extends TestCase
{
    public function testRolesCoverWhereProduction(): void
    {
        self::assertSame(ProductionRole::Bind, LedgerPart02::ROLES['where_opt: WHERE expr']);
    }
}
