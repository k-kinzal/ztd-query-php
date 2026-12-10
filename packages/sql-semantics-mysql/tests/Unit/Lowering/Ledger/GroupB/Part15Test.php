<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\GroupB;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\GroupB\Part15;

#[CoversClass(Part15::class)]
final class Part15Test extends TestCase
{
    public function testRulesReturnsNonEmptyUniqueProductionSignatures(): void
    {
        $rules = Part15::rules();
        self::assertNotEmpty($rules);
        self::assertSame(array_values(array_unique($rules)), $rules);
    }
}
