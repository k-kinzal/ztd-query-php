<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\GroupA;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\GroupA\Part09;

#[CoversClass(Part09::class)]
final class Part09Test extends TestCase
{
    public function testRulesReturnsNonEmptyUniqueProductionSignatures(): void
    {
        $rules = Part09::rules();
        self::assertNotEmpty($rules);
        self::assertSame(array_values(array_unique($rules)), $rules);
    }
}
