<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\SessionAndMaintenanceProductions;

#[CoversClass(SessionAndMaintenanceProductions::class)]
final class SessionAndMaintenanceProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('analyze: ANALYZE_SYM opt_no_write_to_binlog table_or_tables table_list', SessionAndMaintenanceProductions::RULES);
    }
}
