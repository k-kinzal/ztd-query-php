<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;

#[CoversClass(StatementTokens::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class StatementTokensTest extends TestCase
{
    public function testWithinReturnsTheTokensInsideTheSpan(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT (a), b FROM t');

        self::assertNotNull($statement);
        self::assertSame(
            ['(', 'a', ')', ',', 'b'],
            array_map(static fn (Token $token): string => $token->text, (new StatementTokens($statement))->within(new Span(7, 14))),
        );
    }

    public function testWithinLeavesOutTokensCrossingTheSpan(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT abc FROM t');

        self::assertNotNull($statement);
        self::assertSame(
            ['FROM'],
            array_map(static fn (Token $token): string => $token->text, (new StatementTokens($statement))->within(new Span(8, 15))),
        );
    }

    public function testParenthesizedWidensOverTheParenthesesAround(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT (a), b FROM t');

        self::assertNotNull($statement);
        self::assertEquals(new Span(7, 10), (new StatementTokens($statement))->parenthesized(new Span(8, 9)));
    }

    public function testParenthesizedReturnsAnUnparenthesizedSpanUnchanged(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT (a), b FROM t');

        self::assertNotNull($statement);
        self::assertEquals(new Span(12, 13), (new StatementTokens($statement))->parenthesized(new Span(12, 13)));
    }

    public function testNodesReturnsTheNodesOfTheSymbol(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT a FROM t USE INDEX (i) WHERE (x = 1)');

        self::assertNotNull($statement);
        self::assertSame(
            ['USE INDEX (i)'],
            array_map(
                static fn (Node $node): string => StatementTokens::span($node)->slice($statement->toString()),
                (new StatementTokens($statement))->nodes('index_hint_definition'),
            ),
        );
    }

    public function testNodesIsEmptyForASymbolTheStatementDoesNotHold(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT a FROM t');

        self::assertNotNull($statement);
        self::assertSame([], (new StatementTokens($statement))->nodes('where_clause'));
    }

    public function testNodeAtReturnsTheNodeWithExactlyTheSpan(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT a FROM t WHERE (x = 1)');

        self::assertNotNull($statement);
        $node = (new StatementTokens($statement))->nodeAt('where_clause', new Span(16, 29));
        self::assertNotNull($node);
        self::assertSame('where_clause', $node->name);
        self::assertNull((new StatementTokens($statement))->nodeAt('where_clause', new Span(22, 29)));
    }

    public function testChildrenReturnsTheChildrenThatCoverText(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT a FROM t WHERE (x = 1)');

        self::assertNotNull($statement);
        self::assertSame(
            ['WHERE', 'expr'],
            array_map(
                static fn (Node|Token $child): string => $child instanceof Token ? $child->text : $child->name,
                StatementTokens::children((new StatementTokens($statement))->nodes('where_clause')[0]),
            ),
        );
    }

    public function testSpanOfANode(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT a FROM t WHERE (x = 1)');

        self::assertNotNull($statement);
        self::assertEquals(new Span(16, 29), StatementTokens::span((new StatementTokens($statement))->nodes('where_clause')[0]));
    }

    public function testSpanOfAToken(): void
    {
        $token = (new MySqlStatementAnalyzer())->parser()->tokenize('  abc')[0];

        self::assertEquals(new Span(2, 5), StatementTokens::span($token));
    }
}
