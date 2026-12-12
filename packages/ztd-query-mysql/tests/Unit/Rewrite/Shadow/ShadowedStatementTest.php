<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowedStatement;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\SourceText;

#[CoversClass(ShadowedStatement::class)]
final class ShadowedStatementTest extends TestCase
{
    public function testDeclaredNames(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('WITH a AS (SELECT 1), B AS (SELECT * FROM (WITH c AS (SELECT 2) SELECT * FROM c) d) SELECT * FROM a, B');
        self::assertNotNull($statement);

        self::assertSame(['a', 'B'], (new ShadowedStatement($statement, SourceText::of($statement)))->declaredNames());
    }

    public function testDeclaredNamesLeaveOutNestedWithClauses(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('SELECT * FROM (WITH x AS (SELECT 1) SELECT * FROM x) d');
        self::assertNotNull($statement);

        self::assertSame([], (new ShadowedStatement($statement, SourceText::of($statement)))->declaredNames());
    }

    public function testRead(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('/* lead */ SELECT id FROM users WHERE id = ?;');
        self::assertNotNull($statement);
        $shadowed = new ShadowedStatement($statement, SourceText::of($statement));

        self::assertSame("WITH `users` AS (SELECT 1 AS `id`),\n`t` AS (SELECT 2 AS `a`)\nSELECT id FROM users WHERE id = :__ztd_p1", $shadowed->read(['`users` AS (SELECT 1 AS `id`)', '`t` AS (SELECT 2 AS `a`)']));
        self::assertSame('SELECT id FROM users WHERE id = :__ztd_p1', $shadowed->read([]));
    }

    public function testReadJoinsTheStatementsOwnWithClause(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('WITH RECURSIVE r (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r, users');
        self::assertNotNull($statement);

        self::assertSame(
            "WITH RECURSIVE `users` AS (SELECT 1 AS `id`),\nr (n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM r WHERE n < 3) SELECT n FROM r, users",
            (new ShadowedStatement($statement, SourceText::of($statement)))->read(['`users` AS (SELECT 1 AS `id`)']),
        );
    }

    public function testSelect(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('WITH RECURSIVE r (n) AS (SELECT ?) DELETE FROM users WHERE id IN (SELECT n FROM r)');
        self::assertNotNull($statement);

        self::assertSame(
            "WITH RECURSIVE `users` AS (SELECT 1 AS `id`),\nr (n) AS (SELECT :__ztd_p1),\n`s` AS (SELECT 2)\nSELECT `users`.`id` AS `id` FROM users",
            (new ShadowedStatement($statement, SourceText::of($statement)))->select(['`users` AS (SELECT 1 AS `id`)'], ['`s` AS (SELECT 2)'], 'SELECT `users`.`id` AS `id` FROM users'),
        );
    }

    public function testSelectWithoutCtes(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('DELETE FROM users');
        self::assertNotNull($statement);

        self::assertSame('SELECT 1', (new ShadowedStatement($statement, SourceText::of($statement)))->select([], [], 'SELECT 1'));
    }

    public function testOwnCtes(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('WITH a AS (SELECT ?), b (x) AS (SELECT 2) UPDATE users SET id = (SELECT x FROM b)');
        self::assertNotNull($statement);

        self::assertSame(['a AS (SELECT :__ztd_p1)', 'b (x) AS (SELECT 2)'], (new ShadowedStatement($statement, SourceText::of($statement)))->ownCtes());
    }

    public function testTopLevelWith(): void
    {
        $analyzer = new MySqlStatementAnalyzer();
        $declared = $analyzer->analyze('(WITH c AS (SELECT 1) SELECT * FROM c)');
        self::assertNotNull($declared);
        $nested = $analyzer->analyze('SELECT * FROM (WITH c AS (SELECT 1) SELECT * FROM c) d');
        self::assertNotNull($nested);

        self::assertSame('c', ShadowedStatement::topLevelWith($declared)?->ctes[0]?->name);
        self::assertNull(ShadowedStatement::topLevelWith($nested));
    }
}
