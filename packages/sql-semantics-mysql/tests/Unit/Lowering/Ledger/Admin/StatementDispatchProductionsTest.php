<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\StatementDispatchProductions;

#[CoversClass(StatementDispatchProductions::class)]
final class StatementDispatchProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('opt_end_of_input:', StatementDispatchProductions::RULES);
    }
}
