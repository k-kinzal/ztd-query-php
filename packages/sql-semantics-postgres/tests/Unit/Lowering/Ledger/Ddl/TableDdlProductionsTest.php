<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Ddl\TableDdlProductions;

#[CoversClass(TableDdlProductions::class)]
final class TableDdlProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, TableDdlProductions::ROLES['opt_with: WITH']);
    }
}
