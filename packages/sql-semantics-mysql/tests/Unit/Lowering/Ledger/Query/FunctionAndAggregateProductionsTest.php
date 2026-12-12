<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\FunctionAndAggregateProductions;

#[CoversClass(FunctionAndAggregateProductions::class)]
final class FunctionAndAggregateProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('func_datetime_precision:', FunctionAndAggregateProductions::RULES);
    }
}
