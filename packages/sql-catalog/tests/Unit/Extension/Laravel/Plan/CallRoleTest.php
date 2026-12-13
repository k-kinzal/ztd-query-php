<?php

declare(strict_types=1);

namespace Tests\Unit\Extension\Laravel\Plan;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Extension\Laravel\Plan\CallRole;

#[CoversClass(CallRole::class)]
final class CallRoleTest extends TestCase
{
    public function testCasesNameEveryRoleACallCanHave(): void
    {
        self::assertSame(['mutate', 'identity', 'when', 'unless', 'scope', 'terminal', 'raw', 'connection'], array_map(static fn (CallRole $role): string => $role->value, CallRole::cases()));
    }
}
