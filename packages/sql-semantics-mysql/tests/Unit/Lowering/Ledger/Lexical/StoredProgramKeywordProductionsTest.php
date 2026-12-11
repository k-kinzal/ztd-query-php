<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\StoredProgramKeywordProductions;

#[CoversClass(StoredProgramKeywordProductions::class)]
final class StoredProgramKeywordProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('keyword_sp: ACTION', StoredProgramKeywordProductions::RULES);
    }
}
