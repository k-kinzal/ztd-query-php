<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;

#[CoversClass(ProductionRole::class)]
#[Small]
final class ProductionRoleTest extends TestCase
{
    public function testCasesDefineClosedFourRolePartition(): void
    {
        self::assertSame(
            ['bind', 'pass_through', 'object_ref', 'control'],
            array_map(static fn (ProductionRole $role): string => $role->value, ProductionRole::cases()),
        );
    }
}
