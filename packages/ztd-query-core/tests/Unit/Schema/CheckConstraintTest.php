<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\CheckConstraint;

#[CoversClass(CheckConstraint::class)]
final class CheckConstraintTest extends TestCase
{
    public function testKeepsTheNameAndTheConditionAsDeclared(): void
    {
        $check = new CheckConstraint('stock_qty_check', 'qty >= 0');

        self::assertSame('stock_qty_check', $check->name);
        self::assertSame('qty >= 0', $check->expression);
        self::assertTrue($check->enforced);
    }

    public function testKeepsAConstraintThatIsNotEnforced(): void
    {
        $check = new CheckConstraint(null, 'qty >= 0', false);

        self::assertNull($check->name);
        self::assertFalse($check->enforced);
    }
}
