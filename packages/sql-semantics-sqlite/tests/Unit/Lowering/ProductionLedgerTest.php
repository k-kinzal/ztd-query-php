<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\ProductionLedger;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(ProductionLedger::class)]
final class ProductionLedgerTest extends TestCase
{
    public function testAllClaimsAllSqliteProductions(): void
    {
        $all = ProductionLedger::all();
        self::assertCount(409, $all);
    }

    public function testRoleOfReturnsAssignedRole(): void
    {
        self::assertSame(ProductionRole::Bind, ProductionLedger::roleOf('cmd: select'));
        self::assertSame(ProductionRole::Control, ProductionLedger::roleOf('cmd: ROLLBACK trans_opt'));
    }

    public function testVerifyTreeSucceedsOnParsedQuery(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('SELECT 1 + 2');
        ProductionLedger::verifyTree($tree, $platform->productions($profile));

        self::assertSame('SELECT 1 + 2', $tree->toString());
    }
}
