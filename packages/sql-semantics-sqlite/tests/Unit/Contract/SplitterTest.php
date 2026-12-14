<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Contract\Splitter;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(Splitter::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Platform::class)]
final class SplitterTest extends TestCase
{
    public function testSplitSeparatesMultiStatementScript(): void
    {
        $profile = new LanguageProfile(GrammarRelease::Sqlite3472, ParameterStyle::Native);
        $splitter = new Splitter(Platform::shared()->parser($profile));

        $stmts = $splitter->split('SELECT 1; SELECT 2;');
        self::assertSame(['SELECT 1;', ' SELECT 2;'], $stmts);
    }
}
