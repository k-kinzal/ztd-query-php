<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;

#[CoversClass(GrammarRelease::class)]
final class GrammarReleaseTest extends TestCase
{
    public function testGrammarDigestReturnsNonEmptyString(): void
    {
        self::assertNotSame('', GrammarRelease::Sqlite3472->grammarDigest());
    }

    public function testKeywordDigestReturnsNonEmptyString(): void
    {
        self::assertNotSame('', GrammarRelease::Sqlite3472->keywordDigest());
    }

    public function testDatabaseReturnsSqlite(): void
    {
        self::assertSame('sqlite', GrammarRelease::Sqlite3472->database());
    }
}
