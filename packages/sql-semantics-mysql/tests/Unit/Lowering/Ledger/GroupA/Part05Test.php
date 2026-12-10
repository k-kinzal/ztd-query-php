<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\GroupA;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\GroupA\Part05;

#[CoversClass(Part05::class)]
final class Part05Test extends TestCase
{
    public function testRulesReturnsNonEmptyUniqueProductionSignatures(): void
    {
        $rules = Part05::rules();
        self::assertNotEmpty($rules);
        self::assertSame(array_values(array_unique($rules)), $rules);
    }
}
