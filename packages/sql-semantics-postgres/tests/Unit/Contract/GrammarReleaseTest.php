<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;

use function strlen;

#[CoversClass(GrammarRelease::class)]
final class GrammarReleaseTest extends TestCase
{
    #[DataProvider('providerReleases')]
    public function testGrammarDigestIsSha256Hex(GrammarRelease $release): void
    {
        self::assertSame(64, strlen($release->grammarDigest()));
    }

    #[DataProvider('providerReleases')]
    public function testKeywordDigestIsSha256Hex(GrammarRelease $release): void
    {
        self::assertSame(64, strlen($release->keywordDigest()));
    }

    #[DataProvider('providerReleases')]
    public function testDatabaseReturnsPostgresql(GrammarRelease $release): void
    {
        self::assertSame('postgresql', $release->database());
    }

    /**
     * @return iterable<string, array{GrammarRelease}>
     */
    public static function providerReleases(): iterable
    {
        yield 'pg-16.6' => [GrammarRelease::PostgreSql166];
        yield 'pg-17.2' => [GrammarRelease::PostgreSql172];
    }
}
