<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\PostgreSql\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\PostgreSql\Schema\DefaultExpression as Subject;
use SqlParser\Lexer\Token;
use SqlSemantics\Platform\PostgreSql\Semantics;
use SqlSemantics\Span;

#[CoversClass(Subject::class)]
final class DefaultExpressionTest extends TestCase
{
    #[DataProvider('providerDefaultClauses')]
    public function testExtractDefaultInterpretsLiteralKinds(string $column, int|float|bool|string|null $expected): void
    {
        $statement = (new Semantics())->analyze("CREATE TABLE t (c {$column})");

        self::assertSame($expected, (new Subject())->extractDefault($statement->tree(), $statement->declarations()[0]->columns[0]));
    }

    /**
     * @return array<string, array{string, int|float|bool|string|null}>
     */
    public static function providerDefaultClauses(): array
    {
        return [
            'integer before a constraint' => ['INT DEFAULT 12 NOT NULL', 12],
            'decimal' => ['NUMERIC DEFAULT 12.5', 12.5],
            'string' => ["TEXT DEFAULT 'ready'", 'ready'],
            'false' => ['BOOLEAN default false', false],
            'true in mixed case' => ['BOOLEAN DEFAULT tRuE NOT NULL', true],
            'null' => ['TEXT DEFAULT nUlL', null],
            'negative integer' => ['INT DEFAULT -12 CHECK (c > 0)', -12],
            'negative decimal' => ['DECIMAL DEFAULT -12.5 NOT NULL', -12.5],
            'exponent' => ['NUMERIC DEFAULT 1e3', 1000.0],
            'string holding a cast' => ["TEXT DEFAULT 'a::b' UNIQUE", 'a::b'],
            'string holding a newline' => ["TEXT DEFAULT 'line\nvalue'", "line\nvalue"],
            'string with a doubled quote' => ["TEXT DEFAULT 'it''s'", "it's"],
            'empty string' => ["TEXT DEFAULT ''", ''],
            'dollar-quoted string' => ['TEXT DEFAULT $q$a$b$q$', 'a$b'],
            'escape string is kept as written' => ["TEXT DEFAULT E'a\\nb'", "E'a\\nb'"],
            'keyword function' => ['TIMESTAMP DEFAULT CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'],
            'function call' => ['TIMESTAMP DEFAULT now()', 'now()'],
            'expression' => ['INT DEFAULT (2 + 3)', '(2 + 3)'],
            'parenthesized constant' => ['INT DEFAULT ((7))', 7],
            'signed parenthesized constant' => ['INT DEFAULT -(7)', -7],
            'hexadecimal integer' => ['INT DEFAULT 0x1F', 31],
            'integer with underscores' => ['INT DEFAULT 1_000', 1000],
            'no default' => ['TEXT', null],
            'cast string' => ["TEXT DEFAULT 'open'::text", 'open'],
            'cast to a two-word type' => ["VARCHAR(20) DEFAULT 'none'::character varying", 'none'],
            'cast null' => ['TEXT DEFAULT NULL::character varying', null],
            'cast parenthesized string' => ["TEXT DEFAULT ('x')::text", 'x'],
            'one' => ['INT DEFAULT 1', 1],
            'zero' => ['INT DEFAULT 0', 0],
        ];
    }

    public function testConstantReadsACastSignedConstantAndNotAnExpression(): void
    {
        $sql = 'CREATE TABLE t (a INT DEFAULT -(1)::int, b INT DEFAULT 1 + 2)';
        $tree = (new Semantics())->analyze($sql)->tree();
        $cast = (int) strpos($sql, '-(1)');
        $sum = (int) strpos($sql, '1 + 2');

        $castExpression = (new Subject())->expressionAt($tree, new Span($cast, $cast + 9));
        $sumExpression = (new Subject())->expressionAt($tree, new Span($sum, $sum + 5));
        self::assertNotNull($castExpression);
        self::assertNotNull($sumExpression);

        self::assertSame([-1], (new Subject())->constant([$castExpression]));
        self::assertNull((new Subject())->constant([$sumExpression]));
        self::assertNull((new Subject())->constant([]));
    }

    public function testTokenReadsConstantTokens(): void
    {
        $subject = new Subject();

        self::assertSame([12], $subject->token(new Token(0, 'ICONST', '12', 0)));
        self::assertSame([1.5], $subject->token(new Token(0, 'FCONST', '1.5', 0)));
        self::assertSame([true], $subject->token(new Token(0, 'TRUE_P', 'TRUE', 0)));
        self::assertSame([null], $subject->token(new Token(0, 'NULL_P', 'NULL', 0)));
        self::assertNull($subject->token(new Token(0, 'IDENT', 'now', 0)));
    }

    public function testStringReadsStandardAndDollarQuotedStrings(): void
    {
        $subject = new Subject();

        self::assertSame(["it's"], $subject->string("'it''s'"));
        self::assertSame(['a$b'], $subject->string('$q$a$b$q$'));
        self::assertSame([''], $subject->string('$$$$'));
        self::assertNull($subject->string("E'a\\nb'"));
    }

    public function testIntegerReadsEveryBase(): void
    {
        $subject = new Subject();

        self::assertSame([42, 31, 15, 5], [$subject->integer('42'), $subject->integer('0x1F'), $subject->integer('0o17'), $subject->integer('0B101')]);
    }

    public function testSignedNegatesOnlyNumbers(): void
    {
        $subject = new Subject();

        self::assertSame([-2], $subject->signed('-', [2]));
        self::assertSame([2.5], $subject->signed('+', [2.5]));
        self::assertNull($subject->signed('-', ['x']));
        self::assertNull($subject->signed('-', null));
    }

    public function testExpressionAtFindsTheOutermostExpressionOfTheSpan(): void
    {
        $sql = "CREATE TABLE t (a TEXT DEFAULT 'x'::text)";
        $tree = (new Semantics())->analyze($sql)->tree();
        $start = (int) strpos($sql, "'x'");

        self::assertSame("'x'::text", trim((string) (new Subject())->expressionAt($tree, new Span($start, $start + 9))?->toString()));
        self::assertNull((new Subject())->expressionAt($tree, new Span(0, 1)));
    }
}
