<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\Sqlite\Lowering\Ledger\LedgerPart01;

#[CoversClass(LedgerPart01::class)]
final class LedgerPart01Test extends TestCase
{
    public function testRolesCoverInputProduction(): void
    {
        self::assertSame(ProductionRole::PassThrough, LedgerPart01::ROLES['input: cmdlist']);
    }
}
