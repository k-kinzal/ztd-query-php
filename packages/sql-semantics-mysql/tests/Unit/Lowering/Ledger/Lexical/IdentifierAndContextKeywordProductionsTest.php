<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\IdentifierAndContextKeywordProductions;

#[CoversClass(IdentifierAndContextKeywordProductions::class)]
final class IdentifierAndContextKeywordProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('IDENT_sys: IDENT', IdentifierAndContextKeywordProductions::RULES);
    }
}
