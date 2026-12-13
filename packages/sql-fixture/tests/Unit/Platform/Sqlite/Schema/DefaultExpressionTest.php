<?php

declare(strict_types=1);

namespace Tests\Unit\Platform\Sqlite\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlFixture\Platform\Sqlite\Schema\DefaultExpression as Subject;
use SqlParser\Lexer\Token;
use SqlSemantics\Platform\Sqlite\Semantics;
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
            'positive decimal' => ['DECIMAL DEFAULT +12.5', 12.5],
            'exponent' => ['NUMERIC DEFAULT 1e3', 1000.0],
            'hexadecimal integer' => ['INT DEFAULT 0x1f', 31],
            'string holding a cast' => ["TEXT DEFAULT 'a::b' UNIQUE", 'a::b'],
            'string holding a newline' => ["TEXT DEFAULT 'line\nvalue'", "line\nvalue"],
            'string with a doubled quote' => ["TEXT DEFAULT 'it''s'", "it's"],
            'empty string' => ["TEXT DEFAULT ''", ''],
            'bare name' => ['TEXT DEFAULT ready', 'ready'],
            'double-quoted name' => ['TEXT DEFAULT "ready"', 'ready'],
            'bracketed name' => ['TEXT DEFAULT [ready]', 'ready'],
            'blob is kept as written' => ["BLOB DEFAULT x'00ff'", "x'00ff'"],
            'keyword function' => ['TIMESTAMP DEFAULT CURRENT_TIMESTAMP', 'CURRENT_TIMESTAMP'],
            'expression' => ['INT DEFAULT (2 + 3)', '2 + 3'],
            'parenthesized constant' => ['INT DEFAULT ((7))', 7],
            'signed parenthesized constant' => ['INT DEFAULT (-(7))', -7],
            'no default' => ['TEXT', null],
            'one' => ['INT DEFAULT 1', 1],
            'zero' => ['INT DEFAULT 0', 0],
        ];
    }

    public function testConstantReadsASignedConstantAndNotAnExpression(): void
    {
        $tree = (new Semantics())->analyze('CREATE TABLE t (a DEFAULT (-(1)), b DEFAULT (1 + 2))')->tree();
        $constraints = $tree->find('ccons');

        self::assertSame([-1], (new Subject())->constant(array_slice($constraints[0]->children, 1)));
        self::assertNull((new Subject())->constant(array_slice($constraints[1]->children, 1)));
        self::assertNull((new Subject())->constant([]));
    }

    public function testTokenReadsConstantTokens(): void
    {
        $subject = new Subject();

        self::assertSame([12], $subject->token(new Token(0, 'INTEGER', '12', 0)));
        self::assertSame([16], $subject->token(new Token(0, 'INTEGER', '0x10', 0)));
        self::assertSame([1.5], $subject->token(new Token(0, 'FLOAT', '1.5', 0)));
        self::assertSame(["it's"], $subject->token(new Token(0, 'STRING', "'it''s'", 0)));
        self::assertSame([null], $subject->token(new Token(0, 'NULL', 'NULL', 0)));
        self::assertNull($subject->token(new Token(0, 'BLOB', "x'00'", 0)));
    }

    public function testNameValueReadsANameAsTheStringItSpells(): void
    {
        $subject = new Subject();

        self::assertSame(['abc', 'a"b', 'x y', 'q`q', true, false], [
            $subject->nameValue('abc'),
            $subject->nameValue('"a""b"'),
            $subject->nameValue('[x y]'),
            $subject->nameValue('`q``q`'),
            $subject->nameValue('true'),
            $subject->nameValue('FALSE'),
        ]);
    }

    public function testSignedNegatesOnlyNumbers(): void
    {
        $subject = new Subject();

        self::assertSame([-2], $subject->signed('MINUS', [2]));
        self::assertSame([2.5], $subject->signed('PLUS', [2.5]));
        self::assertNull($subject->signed('MINUS', ['x']));
        self::assertNull($subject->signed('MINUS', null));
    }

    public function testConstraintAtFindsTheDefaultConstraintCoveringTheSpan(): void
    {
        $sql = 'CREATE TABLE t (a INT NOT NULL DEFAULT 5)';
        $tree = (new Semantics())->analyze($sql)->tree();
        $start = (int) strpos($sql, '5');

        self::assertSame('DEFAULT 5', trim((string) (new Subject())->constraintAt($tree, new Span($start, $start + 1))?->toString()));
        self::assertNull((new Subject())->constraintAt($tree, new Span(0, 1)));
    }
}
