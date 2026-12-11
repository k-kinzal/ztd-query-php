<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Query\ExpressionProductions;

#[CoversClass(ExpressionProductions::class)]
final class ExpressionProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, ExpressionProductions::ROLES['RowSecurityOptionalExpr: USING ( a_expr )']);
    }
}
