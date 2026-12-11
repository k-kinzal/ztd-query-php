<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\AccountAndPrivilegeProductions;

#[CoversClass(AccountAndPrivilegeProductions::class)]
final class AccountAndPrivilegeProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('change_replication_source_password: MASTER_PASSWORD_SYM', AccountAndPrivilegeProductions::RULES);
    }
}
