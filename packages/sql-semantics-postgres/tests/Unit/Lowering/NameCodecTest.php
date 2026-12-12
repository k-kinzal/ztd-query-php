<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;

#[CoversClass(NameCodec::class)]
final class NameCodecTest extends TestCase
{
    public function testUnquoteFoldsUnquotedAndPreservesQuoted(): void
    {
        self::assertSame('users', NameCodec::unquote('Users'));
        self::assertSame('MixCase', NameCodec::unquote('"MixCase"'));
        self::assertSame('a"b', NameCodec::unquote('"a""b"'));
    }

    public function testExtractNameReadsIdentifiersFromNodes(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT col FROM tbl');
        $colRef = $tree->find('columnref')[0];

        self::assertSame('col', NameCodec::extractName($colRef));
    }

    public function testSpanOfReturnsByteOffsets(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1');
        $span = NameCodec::spanOf($tree);

        self::assertSame(0, $span->start);
        self::assertSame(8, $span->end);
    }

    public function testQualifiedNameHandlesSchemaAndTable(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1 FROM app."Users"');
        $rel = $tree->find('qualified_name')[0];
        $qname = NameCodec::qualifiedName($rel);

        self::assertSame('app', $qname->schema);
        self::assertSame('Users', $qname->name);
    }

    public function testDottedPartsExtractsMultipartIdentifier(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT u.id FROM users u');
        $colRef = $tree->find('columnref')[0];

        self::assertSame(['u', 'id'], NameCodec::dottedParts($colRef));
    }

    public function testChildNodeFindsDirectChild(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1');

        self::assertNotNull(NameCodec::childNode($tree, 'stmtmulti'));
        self::assertNull(NameCodec::childNode($tree, 'nonexistent'));
    }

    public function testChildNodesReturnsMatchingDirectChildren(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1');

        self::assertCount(1, NameCodec::childNodes($tree, 'stmtmulti'));
        self::assertSame([], NameCodec::childNodes($tree, 'nonexistent'));
    }

    public function testHasTokenChecksDirectTokenChild(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT 1');
        $simple = $tree->find('simple_select')[0];

        self::assertTrue(NameCodec::hasToken($simple, 'SELECT'));
        self::assertFalse(NameCodec::hasToken($simple, 'UPDATE'));
    }

    public function testContainsTokenChecksSubtreeTokens(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('SELECT DISTINCT 1');

        self::assertTrue(NameCodec::containsToken($tree, 'DISTINCT'));
        self::assertFalse(NameCodec::containsToken($tree, 'DELETE'));
    }

    public function testTruncateIdentifierEnforcesNamedatalen(): void
    {
        $long = str_repeat('a', 70);
        self::assertSame(63, strlen(NameCodec::truncateIdentifier($long)));
        self::assertSame('short', NameCodec::truncateIdentifier('short'));
        $utf8 = str_repeat('あ', 22);
        self::assertSame(str_repeat('あ', 21), NameCodec::truncateIdentifier($utf8));
    }

    public function testDecodeUnicodeIdentifierDecodesEscapesAndSurrogates(): void
    {
        self::assertSame('data', NameCodec::decodeUnicodeIdentifier('U&"d\\0061t\\0061"'));
        self::assertSame('data', NameCodec::decodeUnicodeIdentifier('U&"d#0061t#0061" UESCAPE \'#\''));
        self::assertSame('a\\b', NameCodec::decodeUnicodeIdentifier('U&"a\\\\b"'));
        self::assertSame('😀', NameCodec::decodeUnicodeIdentifier('U&"\\+01F600"'));
        self::assertSame('😀', NameCodec::decodeUnicodeIdentifier('U&"\\D83D\\DE00"'));
    }

    public function testUnwrapSelectBodyStripsOuterParentheses(): void
    {
        $sql = 'SELECT * FROM (SELECT id FROM users) sub';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $sub = $tree->find('select_with_parens')[0];
        $body = NameCodec::unwrapSelectBody($sub);

        self::assertSame('SELECT id FROM users', NameCodec::spanOf($body)->slice($sql));
    }

    /**
     * @param list<string> $names
     */
    #[TestWith([['id', 'name', 'id'], 'id'])]
    #[TestWith([['A', 'a'], null])]
    public function testFirstDuplicateComparesFoldedNamesExactly(array $names, ?string $expected): void
    {
        self::assertSame($expected, NameCodec::firstDuplicate($names));
    }
}
