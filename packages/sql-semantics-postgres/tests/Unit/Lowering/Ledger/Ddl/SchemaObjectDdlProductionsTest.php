<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Ddl\SchemaObjectDdlProductions;

#[CoversClass(SchemaObjectDdlProductions::class)]
final class SchemaObjectDdlProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, SchemaObjectDdlProductions::ROLES['opt_drop_behavior: CASCADE']);
    }
}
