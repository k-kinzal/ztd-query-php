<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Session\PostgreSqlErrorCursor;

#[CoversClass(PostgreSqlErrorCursor::class)]
final class PostgreSqlErrorCursorTest extends TestCase
{
    public function testRenderPointsAtTheCharacterAsLibpqDoes(): void
    {
        self::assertSame("LINE 1: SELEC 1\n        ^\n", (new PostgreSqlErrorCursor())->render('SELEC 1', 1));
    }

    public function testRenderPointsPastTheEndOfTheStatement(): void
    {
        self::assertSame("LINE 1: SELECT 1 FROM\n                     ^\n", (new PostgreSqlErrorCursor())->render('SELECT 1 FROM', 14));
    }

    public function testRenderShowsTheLineThePositionIsOn(): void
    {
        self::assertSame("LINE 3: WHERE WHERE\n              ^\n", (new PostgreSqlErrorCursor())->render("SELECT 1\nFROM pa\nWHERE WHERE", 24));
    }

    public function testRenderCountsCarriageReturnAndLineFeedAsOneLine(): void
    {
        self::assertSame("LINE 2: SELEC\n        ^\n", (new PostgreSqlErrorCursor())->render("SELECT 1;\r\nSELEC", 12));
    }

    public function testRenderCountsCharactersRatherThanBytes(): void
    {
        self::assertSame("LINE 1: SELECT 'é' FROM\n                       ^\n", (new PostgreSqlErrorCursor())->render("SELECT 'é' FROM", 16));
    }

    public function testRenderShowsATabAsASpace(): void
    {
        self::assertSame("LINE 1: SELEC 1\n        ^\n", (new PostgreSqlErrorCursor())->render("SELEC\t1", 1));
    }

    public function testRenderCutsALongLineAroundThePosition(): void
    {
        $statement = 'SELECT ' . str_repeat('a', 100) . ' FROM';

        $rendered = (new PostgreSqlErrorCursor())->render($statement, 104);

        self::assertSame('LINE 1: ...' . str_repeat('a', 55) . " FROM\n" . str_repeat(' ', 11 + 51) . "^\n", $rendered);
    }

    public function testRenderIsEmptyForAPositionOutsideTheStatement(): void
    {
        self::assertSame('', (new PostgreSqlErrorCursor())->render('SELECT 1', 0));
        self::assertSame('', (new PostgreSqlErrorCursor())->render('SELECT 1', 20));
    }

    public function testLineAroundAnswersTheLineAndItsBounds(): void
    {
        self::assertSame([2, 3, 5, 5], (new PostgreSqlErrorCursor())->lineAround(['a', 'b', "\n", 'c', 'd'], 4));
    }

    public function testCutLeavesAShortLineWhole(): void
    {
        self::assertSame([0, 10, false, false], (new PostgreSqlErrorCursor())->cut(0, 10, 5));
    }

    public function testCutCutsBothEndsOfALongLineAroundAPositionFarIntoIt(): void
    {
        self::assertSame([31, 91, true, true], (new PostgreSqlErrorCursor())->cut(0, 200, 81));
    }

    public function testCutCutsTheEndOfALongLineWhenThePositionIsNearItsStart(): void
    {
        self::assertSame([0, 60, false, true], (new PostgreSqlErrorCursor())->cut(0, 100, 5));
    }
}
