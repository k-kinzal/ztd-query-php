<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\LiteralAndConstantProductions;

#[CoversClass(LiteralAndConstantProductions::class)]
final class LiteralAndConstantProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('NUM_literal: DECIMAL_NUM', LiteralAndConstantProductions::RULES);
    }
}
