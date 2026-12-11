<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Control;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\PrivilegeAndRoleProductions;

#[CoversClass(PrivilegeAndRoleProductions::class)]
final class PrivilegeAndRoleProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::ObjectRef, PrivilegeAndRoleProductions::ROLES['CreateRoleStmt: CREATE ROLE RoleId opt_with OptRoleList']);
    }
}
