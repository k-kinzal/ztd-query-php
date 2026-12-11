<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\AlterTableAndConstraintProductions;

#[CoversClass(AlterTableAndConstraintProductions::class)]
final class AlterTableAndConstraintProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('add_column: ADD opt_column', AlterTableAndConstraintProductions::RULES);
    }
}
