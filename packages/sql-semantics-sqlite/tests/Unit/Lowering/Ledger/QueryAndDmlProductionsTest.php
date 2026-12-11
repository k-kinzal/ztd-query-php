<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\QueryAndDmlProductions;

#[CoversClass(QueryAndDmlProductions::class)]
final class QueryAndDmlProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::Bind, QueryAndDmlProductions::ROLES['select: selectnowith']);
    }
}
