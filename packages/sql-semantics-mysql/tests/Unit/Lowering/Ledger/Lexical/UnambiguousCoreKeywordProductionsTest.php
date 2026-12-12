<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\UnambiguousCoreKeywordProductions;

#[CoversClass(UnambiguousCoreKeywordProductions::class)]
final class UnambiguousCoreKeywordProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('ident_keywords_unambiguous: ACTION', UnambiguousCoreKeywordProductions::RULES);
    }
}
