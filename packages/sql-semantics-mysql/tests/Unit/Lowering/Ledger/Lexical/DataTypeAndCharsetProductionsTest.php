<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Lexical;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Lexical\DataTypeAndCharsetProductions;

#[CoversClass(DataTypeAndCharsetProductions::class)]
final class DataTypeAndCharsetProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('ascii: ASCII_SYM', DataTypeAndCharsetProductions::RULES);
    }
}
