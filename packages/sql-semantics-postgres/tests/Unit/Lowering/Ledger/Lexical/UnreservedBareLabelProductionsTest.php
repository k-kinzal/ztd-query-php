<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Lexical\UnreservedBareLabelProductions;

#[CoversClass(UnreservedBareLabelProductions::class)]
final class UnreservedBareLabelProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::PassThrough, UnreservedBareLabelProductions::ROLES['bare_label_keyword: ABORT_P']);
    }
}
