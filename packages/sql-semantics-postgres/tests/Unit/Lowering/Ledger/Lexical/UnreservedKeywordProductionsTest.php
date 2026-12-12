<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\UnreservedKeywordProductions;

#[CoversClass(UnreservedKeywordProductions::class)]
final class UnreservedKeywordProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, UnreservedKeywordProductions::ROLES['unreserved_keyword: ABORT_P']);
    }
}
