<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;

#[CoversClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
final class LanguageProfileTest extends TestCase
{
    public function testCompatibleWithChecksGrammarLexicalAndParameters(): void
    {
        $a = new LanguageProfile(GrammarRelease::MySql8044, new LexicalSettings('ANSI_QUOTES'), ParameterStyle::Native);
        $b = new LanguageProfile(GrammarRelease::MySql8044, new LexicalSettings('ANSI_QUOTES'), ParameterStyle::Native);
        $diffGrammar = new LanguageProfile(GrammarRelease::MySql910, new LexicalSettings('ANSI_QUOTES'), ParameterStyle::Native);
        $diffLexical = new LanguageProfile(GrammarRelease::MySql8044, new LexicalSettings(''), ParameterStyle::Native);

        self::assertTrue($a->compatibleWith($b));
        self::assertFalse($a->compatibleWith($diffGrammar));
        self::assertFalse($a->compatibleWith($diffLexical));
    }
}
