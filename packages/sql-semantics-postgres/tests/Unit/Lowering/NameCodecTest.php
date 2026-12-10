<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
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
}
