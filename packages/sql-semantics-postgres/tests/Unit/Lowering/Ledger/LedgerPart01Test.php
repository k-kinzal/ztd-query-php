<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use function count;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart01;

#[CoversClass(LedgerPart01::class)]
final class LedgerPart01Test extends TestCase
{
    public function testRolesAreValidProductionRoles(): void
    {
        $roles = LedgerPart01::ROLES;

        self::assertGreaterThan(0, count($roles));
        self::assertContainsOnlyInstancesOf(ProductionRole::class, $roles);
    }
}
