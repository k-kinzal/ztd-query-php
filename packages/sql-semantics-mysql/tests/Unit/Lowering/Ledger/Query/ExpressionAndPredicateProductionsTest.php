<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Query\ExpressionAndPredicateProductions;

#[CoversClass(ExpressionAndPredicateProductions::class)]
final class ExpressionAndPredicateProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('all_or_any: ALL', ExpressionAndPredicateProductions::RULES);
    }
}
