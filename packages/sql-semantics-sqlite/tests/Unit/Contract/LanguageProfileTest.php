<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;

#[CoversClass(LanguageProfile::class)]
final class LanguageProfileTest extends TestCase
{
    public function testCompatibleWithComparesReleaseAndParameterStyle(): void
    {
        $a = new LanguageProfile(GrammarRelease::Sqlite3472, ParameterStyle::Native);
        $b = new LanguageProfile(GrammarRelease::Sqlite3472, ParameterStyle::Native);
        $c = new LanguageProfile(GrammarRelease::Sqlite3472, ParameterStyle::Named);

        self::assertTrue($a->compatibleWith($b));
        self::assertFalse($a->compatibleWith($c));
    }
}
