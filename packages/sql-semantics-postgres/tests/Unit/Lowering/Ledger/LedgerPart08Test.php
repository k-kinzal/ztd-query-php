<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use function count;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart08;

#[CoversClass(LedgerPart08::class)]
final class LedgerPart08Test extends TestCase
{
    public function testRolesAreValidProductionRoles(): void
    {
        $roles = LedgerPart08::ROLES;

        self::assertGreaterThan(0, count($roles));
        self::assertContainsOnlyInstancesOf(ProductionRole::class, $roles);
    }
}
