<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\ViewAndTriggerProductions;

#[CoversClass(ViewAndTriggerProductions::class)]
final class ViewAndTriggerProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('alter_view_stmt: ALTER definer_opt view_tail', ViewAndTriggerProductions::RULES);
    }
}
