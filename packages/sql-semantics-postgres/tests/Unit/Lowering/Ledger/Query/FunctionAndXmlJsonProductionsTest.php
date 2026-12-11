<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Query;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Query\FunctionAndXmlJsonProductions;

#[CoversClass(FunctionAndXmlJsonProductions::class)]
final class FunctionAndXmlJsonProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, FunctionAndXmlJsonProductions::ROLES['func_args: ( func_args_list )']);
    }
}
