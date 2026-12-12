<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\ExpressionAndIdentifierProductions;

#[CoversClass(ExpressionAndIdentifierProductions::class)]
final class ExpressionAndIdentifierProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::Bind, ExpressionAndIdentifierProductions::ROLES['expr: term']);
    }
}
