<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\TransactionAndLockProductions;

#[CoversClass(TransactionAndLockProductions::class)]
final class TransactionAndLockProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('begin: BEGIN_SYM opt_work', TransactionAndLockProductions::RULES);
    }
}
