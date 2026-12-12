<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\FromJoinAndClauseProductions;

#[CoversClass(FromJoinAndClauseProductions::class)]
final class FromJoinAndClauseProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('alter_order_clause: ORDER_SYM BY alter_order_list', FromJoinAndClauseProductions::RULES);
    }
}
