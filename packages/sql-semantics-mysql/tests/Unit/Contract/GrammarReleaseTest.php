<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;

#[CoversClass(GrammarRelease::class)]
final class GrammarReleaseTest extends TestCase
{
    public function testDatabaseReturnsMysql(): void
    {
        self::assertSame('mysql', GrammarRelease::MySql8044->database());
    }

    public function testGrammarDigestDiffersAcrossMajorReleases(): void
    {
        self::assertNotSame(
            GrammarRelease::MySql5651->grammarDigest(),
            GrammarRelease::MySql910->grammarDigest(),
        );
    }

    public function testKeywordDigestDiffersAcrossMajorReleases(): void
    {
        self::assertNotSame(
            GrammarRelease::MySql5651->keywordDigest(),
            GrammarRelease::MySql910->keywordDigest(),
        );
    }
}
