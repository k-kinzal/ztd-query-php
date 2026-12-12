<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\ParameterMarkers;

#[CoversClass(ParameterMarkers::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class ParameterMarkersTest extends TestCase
{
    public function testMarkerNamesThePosition(): void
    {
        self::assertSame(':__ztd_p3', ParameterMarkers::marker(3));
    }

    public function testRestoreLeavesAStatementWithoutParametersAlone(): void
    {
        self::assertSame('SELECT 1', (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('SELECT 1', 0));
    }

    public function testRestoreWritesMarkersKeptInOrderBackAsPlaceholders(): void
    {
        self::assertSame(
            'SELECT ?, ? FROM t WHERE a = ?',
            (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('SELECT :__ztd_p1, :__ztd_p2 FROM t WHERE a = :__ztd_p3', 3),
        );
    }

    public function testRestoreLeavesNamedParametersAlone(): void
    {
        self::assertSame(
            'SELECT :other, ?',
            (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('SELECT :other, :__ztd_p1', 1),
        );
    }

    public function testRestoreBindsReorderedMarkersOnceInACte(): void
    {
        self::assertSame(
            "WITH `__ztd_params` AS (SELECT ? AS `__ztd_p1`, ? AS `__ztd_p2`)\n"
            . 'SELECT (SELECT `__ztd_p2` FROM `__ztd_params`), (SELECT `__ztd_p1` FROM `__ztd_params`)',
            (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('SELECT :__ztd_p2, :__ztd_p1', 2),
        );
    }

    public function testRestoreBindsARepeatedMarkerOnce(): void
    {
        self::assertSame(
            "WITH `__ztd_params` AS (SELECT ? AS `__ztd_p1`)\n"
            . 'SELECT (SELECT `__ztd_p1` FROM `__ztd_params`), (SELECT `__ztd_p1` FROM `__ztd_params`)',
            (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('SELECT :__ztd_p1, :__ztd_p1', 1),
        );
    }

    public function testRestoreRejectsAStatementItCannotTokenize(): void
    {
        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Cannot bind the parameters of the rewritten statement');

        (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore("SELECT 'unterminated", 1);
    }

    public function testRestoreRejectsAReorderedLimitParameter(): void
    {
        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('A LIMIT parameter that the rewrite moves');

        (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('SELECT :__ztd_p2 FROM t LIMIT :__ztd_p1', 2);
    }

    public function testHoistedPrependsTheCteToAStatementWithoutWith(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT :__ztd_p2, :__ztd_p1';
        $tokens = $analyzer->parser()->tokenize($sql);

        self::assertSame(
            "WITH `__ztd_params` AS (SELECT ? AS `__ztd_p1`, ? AS `__ztd_p2`)\n"
            . 'SELECT (SELECT `__ztd_p2` FROM `__ztd_params`), (SELECT `__ztd_p1` FROM `__ztd_params`)',
            (new ParameterMarkers($analyzer))->hoisted($sql, [[$tokens[1], 2], [$tokens[3], 1]], 2),
        );
    }

    public function testHoistedAddsTheCteFirstToAnExistingWithClause(): void
    {
        self::assertSame(
            'WITH `__ztd_params` AS (SELECT ? AS `__ztd_p1`, ? AS `__ztd_p2`), c AS (SELECT 1) '
            . 'SELECT (SELECT `__ztd_p2` FROM `__ztd_params`), (SELECT `__ztd_p1` FROM `__ztd_params`) FROM c',
            (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('WITH c AS (SELECT 1) SELECT :__ztd_p2, :__ztd_p1 FROM c', 2),
        );
    }

    public function testHoistedAddsTheCteAfterRecursive(): void
    {
        self::assertSame(
            'WITH RECURSIVE `__ztd_params` AS (SELECT ? AS `__ztd_p1`, ? AS `__ztd_p2`), c AS (SELECT 1) '
            . 'SELECT (SELECT `__ztd_p2` FROM `__ztd_params`), (SELECT `__ztd_p1` FROM `__ztd_params`) FROM c',
            (new ParameterMarkers(new MySqlStatementAnalyzer()))->restore('WITH RECURSIVE c AS (SELECT 1) SELECT :__ztd_p2, :__ztd_p1 FROM c', 2),
        );
    }

    public function testHoistedRejectsAMarkerInLimit(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT :__ztd_p2 LIMIT :__ztd_p1';
        $tokens = $analyzer->parser()->tokenize($sql);

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('A LIMIT parameter that the rewrite moves');

        (new ParameterMarkers($analyzer))->hoisted($sql, [[$tokens[1], 2], [$tokens[3], 1]], 2);
    }

    public function testAssertNotInLimitAcceptsMarkersOutsideLimit(): void
    {
        $this->expectNotToPerformAssertions();

        (new ParameterMarkers(new MySqlStatementAnalyzer()))->assertNotInLimit('SELECT :__ztd_p1 FROM t LIMIT 1');
    }

    public function testAssertNotInLimitRejectsAMarkerInLimit(): void
    {
        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('A LIMIT parameter that the rewrite moves');

        (new ParameterMarkers(new MySqlStatementAnalyzer()))->assertNotInLimit('SELECT a FROM t LIMIT 5, :__ztd_p1');
    }

    public function testAssertNotInLimitRejectsAStatementItCannotParse(): void
    {
        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('Cannot bind the parameters of the rewritten statement');

        (new ParameterMarkers(new MySqlStatementAnalyzer()))->assertNotInLimit('SELEC 1');
    }

    #[TestWith([':__ztd_p7', 7])]
    #[TestWith([':__ztd_p12', 12])]
    #[TestWith([':__ztd_pX', null])]
    #[TestWith([':name', null])]
    #[TestWith(['?', null])]
    #[TestWith(['__ztd_p1', null])]
    public function testPosition(string $text, ?int $expected): void
    {
        $analyzer = new MySqlStatementAnalyzer();

        self::assertSame($expected, (new ParameterMarkers($analyzer))->position($analyzer->parser()->tokenize($text)[0]));
    }

    public function testReplacedReplacesTokensByOtherText(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $sql = 'SELECT :__ztd_p2, :__ztd_p1';
        $tokens = $analyzer->parser()->tokenize($sql);

        self::assertSame('SELECT A, BB', (new ParameterMarkers($analyzer))->replaced($sql, [[$tokens[1], 'A'], [$tokens[3], 'BB']]));
        self::assertSame($sql, (new ParameterMarkers($analyzer))->replaced($sql, []));
    }
}
