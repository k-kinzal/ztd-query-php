<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\IdentifierAndKeywordProductions;

#[CoversClass(IdentifierAndKeywordProductions::class)]
final class IdentifierAndKeywordProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, IdentifierAndKeywordProductions::ROLES['opt_single_name: ColId']);
    }
}
