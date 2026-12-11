<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\ReplicationProductions;

#[CoversClass(ReplicationProductions::class)]
final class ReplicationProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('assign_gtids_to_anonymous_transactions_def: LOCAL_SYM', ReplicationProductions::RULES);
    }
}
