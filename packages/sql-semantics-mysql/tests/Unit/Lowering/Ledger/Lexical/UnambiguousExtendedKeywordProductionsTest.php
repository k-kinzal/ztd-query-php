<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\UnambiguousExtendedKeywordProductions;

#[CoversClass(UnambiguousExtendedKeywordProductions::class)]
final class UnambiguousExtendedKeywordProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('ident_keywords_unambiguous: ACCOUNT_SYM', UnambiguousExtendedKeywordProductions::RULES);
    }
}
