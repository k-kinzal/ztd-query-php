<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\FullTextMatches;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementTokens;

#[CoversClass(FullTextMatches::class)]
final class FullTextMatchesTest extends TestCase
{
    public function testEdits(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze("SELECT id FROM items WHERE MATCH (title, body) AGAINST ('x' IN BOOLEAN MODE)");
        self::assertNotNull($statement);
        $source = SourceText::of($statement);

        $edits = (new FullTextMatches())->edits($source, new StatementTokens($statement));

        self::assertSame(
            "SELECT id FROM items WHERE (CASE WHEN LOCATE(LOWER(NULLIF(TRIM(CAST(('x') AS CHAR)), '')),"
            . " LOWER(CONCAT_WS(' ', COALESCE(CAST((title) AS CHAR), ''), COALESCE(CAST((body) AS CHAR), '')))) > 0 THEN 1.0 ELSE 0.0 END)",
            $source->withEdits($edits)->slice($statement->span()),
        );
    }

    public function testEditsOfAStatementWithoutAMatch(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT id FROM items WHERE LOCATE(?, body) > 0');
        self::assertNotNull($statement);

        self::assertSame([], (new FullTextMatches())->edits(SourceText::of($statement), new StatementTokens($statement)));
    }

    public function testEdit(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT MATCH(body) AGAINST (?) FROM items');
        self::assertNotNull($statement);
        $expression = (new StatementTokens($statement))->nodeAt('simple_expr', new Span(7, 30));
        self::assertNotNull($expression);

        self::assertEquals(
            [
                new Span(7, 30),
                "(CASE WHEN LOCATE(LOWER(NULLIF(TRIM(CAST((:__ztd_p1) AS CHAR)), '')), LOWER(CONCAT_WS(' ', COALESCE(CAST((body) AS CHAR), '')))) > 0 THEN 1.0 ELSE 0.0 END)",
            ],
            (new FullTextMatches())->edit($expression, SourceText::of($statement)),
        );
    }

    public function testEditLeavesAnExpressionThatIsNotAMatch(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT body FROM items');
        self::assertNotNull($statement);
        $expression = (new StatementTokens($statement))->nodeAt('simple_expr', new Span(7, 11));
        self::assertNotNull($expression);

        self::assertNull((new FullTextMatches())->edit($expression, SourceText::of($statement)));
    }
}
