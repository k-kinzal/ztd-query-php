<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\Splitter;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(Splitter::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(Platform::class)]
final class SplitterTest extends TestCase
{
    public function testSplitSeparatesMultipleStatementsAndIgnoresSemicolonsInStrings(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $splitter = new Splitter($parser);
        $parts = $splitter->split("SELECT 'a;b'; SELECT 2");

        self::assertCount(2, $parts);
        self::assertSame("SELECT 'a;b';", $parts[0]);
        self::assertSame(' SELECT 2', $parts[1]);
    }
}
