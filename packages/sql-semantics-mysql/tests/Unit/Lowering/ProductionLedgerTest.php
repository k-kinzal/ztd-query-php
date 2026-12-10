<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;

#[CoversClass(ProductionLedger::class)]
final class ProductionLedgerTest extends TestCase
{
    public function testAllReturnsCompleteDeduplicatedProductionSignatures(): void
    {
        $all = ProductionLedger::all();

        self::assertGreaterThan(4000, count($all));
        self::assertSame(array_values(array_unique($all)), $all);
    }
}
