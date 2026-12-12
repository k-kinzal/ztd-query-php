<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Contract\LanguageProfile;
use SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle;

#[CoversClass(LanguageProfile::class)]
final class LanguageProfileTest extends TestCase
{
    public function testCompatibleWithComparesParameterStyles(): void
    {
        $native17 = new LanguageProfile(GrammarRelease::PostgreSql172, ParameterStyle::Native);
        $native16 = new LanguageProfile(GrammarRelease::PostgreSql166, ParameterStyle::Native);
        $named17 = new LanguageProfile(GrammarRelease::PostgreSql172, ParameterStyle::Named);

        self::assertTrue($native17->compatibleWith($native16));
        self::assertFalse($native17->compatibleWith($named17));
    }
}
