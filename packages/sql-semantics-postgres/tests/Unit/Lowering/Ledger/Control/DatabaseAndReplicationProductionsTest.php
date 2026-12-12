<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Control;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Control\DatabaseAndReplicationProductions;

#[CoversClass(DatabaseAndReplicationProductions::class)]
final class DatabaseAndReplicationProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, DatabaseAndReplicationProductions::ROLES['OptTableSpace: TABLESPACE name']);
    }
}
