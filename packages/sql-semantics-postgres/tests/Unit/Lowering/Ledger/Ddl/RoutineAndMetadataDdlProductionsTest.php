<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Ddl\RoutineAndMetadataDdlProductions;

#[CoversClass(RoutineAndMetadataDdlProductions::class)]
final class RoutineAndMetadataDdlProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::Control, RoutineAndMetadataDdlProductions::ROLES['CallStmt: CALL func_application']);
    }
}
