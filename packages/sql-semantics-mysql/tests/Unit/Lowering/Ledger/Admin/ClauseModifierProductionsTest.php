<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\ClauseModifierProductions;

#[CoversClass(ClauseModifierProductions::class)]
final class ClauseModifierProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('all_key_opt: COMMENT_SYM TEXT_STRING_sys', ClauseModifierProductions::RULES);
    }
}
