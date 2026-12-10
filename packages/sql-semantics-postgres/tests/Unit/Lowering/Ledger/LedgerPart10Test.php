<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use function count;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\LedgerPart10;

#[CoversClass(LedgerPart10::class)]
final class LedgerPart10Test extends TestCase
{
    public function testRolesAreValidProductionRoles(): void
    {
        $roles = LedgerPart10::ROLES;

        self::assertGreaterThan(0, count($roles));
        self::assertContainsOnlyInstancesOf(ProductionRole::class, $roles);
    }
}
