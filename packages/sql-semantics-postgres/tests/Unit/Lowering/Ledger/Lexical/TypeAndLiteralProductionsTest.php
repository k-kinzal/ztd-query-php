<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\TypeAndLiteralProductions;

#[CoversClass(TypeAndLiteralProductions::class)]
final class TypeAndLiteralProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, TypeAndLiteralProductions::ROLES['opt_boolean_or_string: TRUE_P']);
    }
}
