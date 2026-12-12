<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\SchemaAndControlProductions;

#[CoversClass(SchemaAndControlProductions::class)]
final class SchemaAndControlProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::Control, SchemaAndControlProductions::ROLES['cmd: BEGIN transtype trans_opt']);
    }
}
