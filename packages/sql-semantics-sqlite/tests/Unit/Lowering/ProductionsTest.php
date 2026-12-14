<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(Productions::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Platform::class)]
final class ProductionsTest extends TestCase
{
    public function testLoadReadsProductionsFile(): void
    {
        $path = dirname(__DIR__, 3) . '/resources/productions/sqlite-3.47.2.php';
        $prods = Productions::load($path);
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('SELECT 1');

        self::assertNotSame('', $prods->signature($tree));
    }

    public function testSignatureFormatsNodeRule(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('SELECT 1');
        $prods = $platform->productions($profile);

        self::assertStringContainsString(':', $prods->signature($tree));
    }
}
