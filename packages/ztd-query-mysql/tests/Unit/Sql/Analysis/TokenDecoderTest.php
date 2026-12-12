<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\TokenDecoder;

#[CoversClass(TokenDecoder::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class TokenDecoderTest extends TestCase
{
    #[TestWith(['`a``b`', 'a`b'])]
    #[TestWith(['abc', 'abc'])]
    #[TestWith(['`select`', 'select'])]
    public function testName(string $text, string $expected): void
    {
        $token = (new MySqlStatementAnalyzer())->parser()->tokenize($text)[0];

        self::assertSame($expected, (new TokenDecoder())->name($token));
    }

    public function testNameReadsADoubleQuotedIdentifierUnderAnsiQuotes(): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, \SqlSemantics\Platform\MySql\Mode::fromString('ANSI_QUOTES'));

        self::assertSame('a"b', (new TokenDecoder())->name($analyzer->parser()->tokenize('"a""b"')[0]));
    }

    #[TestWith(["'it''s'", "it's"])]
    #[TestWith(["'it\\'s'", "it's"])]
    #[TestWith(['"dq""x"', 'dq"x'])]
    #[TestWith(["'a\\tb'", "a\tb"])]
    #[TestWith(["'\\0\\b\\n\\r\\Z\\\\'", "\0\x08\n\r\x1A\\"])]
    #[TestWith(["'\\%\\_'", '\\%\\_'])]
    #[TestWith(["'\\q'", 'q'])]
    #[TestWith(["N'nat'", 'nat'])]
    #[TestWith(["''", ''])]
    public function testString(string $text, string $expected): void
    {
        $token = (new MySqlStatementAnalyzer())->parser()->tokenize($text)[0];

        self::assertSame($expected, (new TokenDecoder())->string($token));
    }

    #[TestWith(["'it''s'", "it's"])]
    #[TestWith(["'a\\tb'", 'a\\tb'])]
    #[TestWith(["'a\\'", 'a\\'])]
    public function testStringWithoutBackslashEscapes(string $text, string $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer(null, \SqlSemantics\Platform\MySql\Mode::fromString('NO_BACKSLASH_ESCAPES'));

        self::assertSame($expected, (new TokenDecoder(false))->string($analyzer->parser()->tokenize($text)[0]));
    }

    #[TestWith(["'s'", 's'])]
    #[TestWith(["N'n'", 'n'])]
    #[TestWith(['12', 12])]
    #[TestWith(['9223372036854775807', 9223372036854775807])]
    #[TestWith(['18446744073709551615', 1.8446744073709552E+19])]
    #[TestWith(['1.5', 1.5])]
    #[TestWith(['1e3', 1000.0])]
    #[TestWith(['NULL', null])]
    #[TestWith(['TRUE', true])]
    #[TestWith(['false', false])]
    #[TestWith(["x'0A'", "x'0A'"])]
    #[TestWith(['abc', 'abc'])]
    public function testLiteral(string $text, string|int|float|bool|null $expected): void
    {
        $token = (new MySqlStatementAnalyzer())->parser()->tokenize($text)[0];

        self::assertSame($expected, (new TokenDecoder())->literal($token));
    }

    #[TestWith(['42', 42])]
    #[TestWith(['-7', -7])]
    #[TestWith(['99999999999999999999', 1.0E+20])]
    public function testInteger(string $text, int|float $expected): void
    {
        self::assertSame($expected, TokenDecoder::integer($text));
    }
}
