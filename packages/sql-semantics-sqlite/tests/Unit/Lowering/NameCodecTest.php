<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Platform;

#[CoversClass(NameCodec::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Platform::class)]
final class NameCodecTest extends TestCase
{
    public function testUnquoteHandlesAllSqliteQuoteForms(): void
    {
        self::assertSame('foo', NameCodec::unquote('foo'));
        self::assertSame('a"b', NameCodec::unquote('"a""b"'));
        self::assertSame('a`b', NameCodec::unquote('`a``b`'));
        self::assertSame('my col', NameCodec::unquote('[my col]'));
    }

    public function testNormalizeLowercasesAscii(): void
    {
        self::assertSame('users', NameCodec::normalize('Users'));
    }

    public function testExtractNameReadsNodeOrToken(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $nm = $platform->parser($profile)->parse('SELECT id FROM "MyTable"')->find('nm')[0] ?? null;
        self::assertNotNull($nm);
        self::assertSame('MyTable', NameCodec::extractName($nm));
    }

    public function testSpanOfComputesByteRange(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('SELECT 1');
        $span = NameCodec::spanOf($tree);
        self::assertSame(0, $span->start);
        self::assertSame(8, $span->end);
    }

    public function testCoverSpanSpansMultipleElements(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tokens = $platform->parser($profile)->parse('SELECT a, b FROM t')->tokens();
        $span = NameCodec::coverSpan([$tokens[0], $tokens[count($tokens) - 1]]);
        self::assertSame(0, $span->start);
        self::assertSame(18, $span->end);
    }

    public function testFromNmAndDbnmExtractsSchemaAndName(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('SELECT * FROM main.users');
        $nm = $tree->find('nm')[0] ?? null;
        $dbnm = $tree->find('dbnm')[0] ?? null;
        self::assertNotNull($nm);
        self::assertNotNull($dbnm);
        $qname = NameCodec::fromNmAndDbnm($nm, $dbnm);
        self::assertSame('main', $qname->schema);
        self::assertSame('users', $qname->name);
    }

    public function testFromFullnameExtractsQualifiedName(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $full = $platform->parser($profile)->parse('DROP TABLE main.users')->find('fullname')[0] ?? null;
        self::assertNotNull($full);
        $qname = NameCodec::fromFullname($full);
        self::assertSame('main', $qname->schema);
        self::assertSame('users', $qname->name);
    }

    public function testFromXfullnameExtractsNameAndAlias(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $xfull = $platform->parser($profile)->parse('DELETE FROM main.users AS u')->find('xfullname')[0] ?? null;
        self::assertNotNull($xfull);
        [$qname, $alias] = NameCodec::fromXfullname($xfull);
        self::assertSame('users', $qname->name);
        self::assertSame('u', $alias);
    }

    public function testExtractAliasReadsAsClause(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $as = $platform->parser($profile)->parse('SELECT 1 AS one')->find('as')[0] ?? null;
        self::assertSame('one', NameCodec::extractAlias($as));
        self::assertNull(NameCodec::extractAlias(null));
    }

    public function testChildNodeFindsDirectChild(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse('SELECT 1')->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        self::assertNotNull(NameCodec::childNode($cmd, 'select'));
        self::assertNull(NameCodec::childNode($cmd, 'nonexistent'));
    }

    public function testChildNodesReturnsMatchingDirectChildren(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse('CREATE INDEX idx ON users(id)')->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        self::assertCount(2, NameCodec::childNodes($cmd, 'nm'));
    }

    public function testHasTokenChecksDirectTokenChildren(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse('BEGIN TRANSACTION')->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        self::assertTrue(NameCodec::hasToken($cmd, 'BEGIN'));
        self::assertFalse(NameCodec::hasToken($cmd, 'COMMIT'));
    }

    /**
     * @param list<string> $names
     */
    #[TestWith([['id', 'name', 'ID'], 'ID'])]
    #[TestWith([['id', 'name'], null])]
    public function testFirstDuplicateComparesNamesIgnoringAsciiCase(array $names, ?string $expected): void
    {
        self::assertSame($expected, NameCodec::firstDuplicate($names));
    }

    public function testRequiredNameDecodesANameAndRefusesAZeroLengthOne(): void
    {
        self::assertSame('users', NameCodec::requiredName(new Token(0, 'ID', '"users"', 0)));
        $this->expectException(AnalysisException::class);
        NameCodec::requiredName(new Token(0, 'ID', '""', 0));
    }

    public function testNonEmptyNameRefusesAZeroLengthName(): void
    {
        self::assertSame('a', NameCodec::nonEmptyName('a'));
        $this->expectException(AnalysisException::class);
        $this->expectExceptionMessage('The semantic model cannot represent a table, view, index or column with a zero-length name.');
        NameCodec::nonEmptyName('');
    }

    public function testUnrollAnswersTheLevelsOfALeftRecursiveListInTextOrder(): void
    {
        $platform = Platform::shared();
        $sql = 'SELECT 1 ORDER BY a, b, c';
        $lists = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('sortlist');
        self::assertCount(3, $lists);

        $levels = NameCodec::unroll($lists[0], static fn (Node $level): ?Node => NameCodec::childNode($level, 'sortlist'));

        self::assertSame([$lists[2], $lists[1], $lists[0]], $levels);
        self::assertSame([$lists[2]], NameCodec::unroll($lists[2], static fn (Node $level): ?Node => null));
    }
}
