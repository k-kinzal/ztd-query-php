<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\PartitionProductions;

#[CoversClass(PartitionProductions::class)]
final class PartitionProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('add_part_extra:', PartitionProductions::RULES);
    }
}
