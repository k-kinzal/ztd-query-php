<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\TableDefinitionProductions;

#[CoversClass(TableDefinitionProductions::class)]
final class TableDefinitionProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('attribute: AUTO_INC', TableDefinitionProductions::RULES);
    }
}
