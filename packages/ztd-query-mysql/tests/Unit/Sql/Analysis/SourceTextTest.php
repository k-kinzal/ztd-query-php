<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\ParameterMarkers;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;

#[CoversClass(SourceText::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(ParameterMarkers::class)]
final class SourceTextTest extends TestCase
{
    public function testOfReadsEachPositionalParameterAsTheMarkerOfItsPosition(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT ? + ? FROM t WHERE a = ?');

        self::assertNotNull($statement);
        self::assertSame(
            'SELECT :__ztd_p1 + :__ztd_p2 FROM t WHERE a = :__ztd_p3',
            SourceText::of($statement)->slice($statement->span()),
        );
    }

    public function testOfLeavesNamedParametersAlone(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT :a, :b');

        self::assertNotNull($statement);
        self::assertSame('SELECT :a, :b', SourceText::of($statement)->slice($statement->span()));
    }

    public function testPositionalCountCountsThePositionalParameters(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT ? + ? FROM t WHERE a = ?');

        self::assertNotNull($statement);
        self::assertSame(3, SourceText::of($statement)->positionalCount());
    }

    public function testPositionalCountIsZeroForNamedParameters(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT :a, :b');

        self::assertNotNull($statement);
        self::assertSame(0, SourceText::of($statement)->positionalCount());
    }

    public function testWithEditsReplacesTheEditsInsideTheEditedSpan(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT ? + ? FROM t WHERE a = ?');

        self::assertNotNull($statement);
        $edited = SourceText::of($statement)->withEdits([[new Span(7, 12), 'X']]);
        self::assertSame('SELECT X FROM t WHERE a = :__ztd_p3', $edited->slice($statement->span()));
        self::assertSame(3, $edited->positionalCount());
    }

    public function testWithEditsKeepsTheOriginalUnchanged(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT ? FROM t');

        self::assertNotNull($statement);
        $source = SourceText::of($statement);
        $source->withEdits([[new Span(14, 15), 'u']]);
        self::assertSame('SELECT :__ztd_p1 FROM t', $source->slice($statement->span()));
    }

    public function testSliceAppliesOnlyTheEditsInsideTheSpan(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT ? + ? FROM t WHERE a = ?');

        self::assertNotNull($statement);
        $source = SourceText::of($statement)->withEdits([[new Span(18, 19), 'u']]);
        self::assertSame(':__ztd_p2 FROM u', $source->slice(new Span(11, 19)));
        self::assertSame('a = :__ztd_p3', $source->slice(new Span(26, 31)));
    }
}
