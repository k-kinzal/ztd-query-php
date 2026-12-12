<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\SelectAndCteProductions;

#[CoversClass(SelectAndCteProductions::class)]
final class SelectAndCteProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('as_create_query_expression: AS query_expression_with_opt_locking_clauses', SelectAndCteProductions::RULES);
    }
}
